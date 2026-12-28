<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\Previewable;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\Searchable;
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Since;

/**
 * The events a list of the UI asks for, by the query parameters of buggregator/server:
 * `type`, `project`, `window` or `from` and `to`, `q`, `limit`, `offset` or `page`, and the feed filters as
 * `host=web-1`, `not.level=debug`, `tag=feature:checkout`. Values of one filter key are OR-ed, keys AND-ed.
 * Trap adds `since`, a cursor of the HTTP API, which the caller reads.
 *
 * @internal
 */
final class EventQuery
{
    /** At most so many values of one key in the facet counts. */
    private const FACET_VALUES = 50;

    /** A wider histogram gets wider buckets. */
    private const MAX_BUCKETS = 1440;

    public const MAX_BUCKET = 366 * 24 * 3600;

    /** The longest window and widened bucket, 100 years: longer ones would overflow the bucket arithmetic. */
    private const MAX_SPAN = 100 * 366 * 24 * 3600;

    /**
     * @param list<non-empty-string> $types Any type when empty.
     * @param list<non-empty-string> $projects Project keys; any project when empty.
     * @param float|null $since Events since this Unix time; all when null.
     * @param float|null $until Events till this Unix time, inclusive; all when null.
     * @param list<array{key: non-empty-string, values: list<string>, not: bool}> $filters
     * @param list<non-empty-string> $words Words the search text of an event has all of, in lower case.
     * @param int<0, max> $limit The number of events; all when 0.
     * @param int<0, max> $offset
     * @param Since|null $after Only the events after a cursor.
     * @param \Closure(Event): bool|null $match The conditions on the fields and the text, see {@see EventViewApi}.
     */
    public function __construct(
        public readonly array $types = [],
        public readonly array $projects = [],
        public readonly ?float $since = null,
        public readonly array $filters = [],
        public readonly array $words = [],
        public readonly int $limit = 0,
        public readonly int $offset = 0,
        public readonly ?float $until = null,
        public readonly ?Since $after = null,
        public readonly ?\Closure $match = null,
    ) {}

    /**
     * @param string $query A raw query string: PHP's own parsing keeps one value of a repeated key
     *        and turns the dot of `not.level` into an underscore.
     * @param Since|null $after The `since` of the query, read by the caller.
     * @param \Closure(Event): bool|null $match The `where`, `search` and `match` of the query, read by the caller.
     */
    public static function fromQueryString(string $query, ?Since $after = null, ?\Closure $match = null): self
    {
        $params = self::params($query);
        $one = static fn(string $key): string => ($params[$key] ?? [])[0] ?? '';

        /** @var array<non-empty-string, array{key: non-empty-string, values: list<string>, not: bool}> $filters */
        $filters = [];
        foreach ($params as $name => $values) {
            $not = \str_starts_with($name, 'not.');
            $key = $not ? \substr($name, 4) : $name;
            foreach ($values as $value) {
                if ($key === 'tag') {
                    [$tag, $value] = \explode(':', $value, 2) + [1 => null];
                    $tag = \trim($tag);
                    if ($value === null || $tag === '') {
                        continue;
                    }
                    $filterKey = Facets::TAG_PREFIX . $tag;
                } else {
                    $filterKey = $key;
                }

                // As the event keeps it
                $value = Facets::cut(Facets::normalize($filterKey, $value));
                if ($value === '' || !Facets::isKey($filterKey)) {
                    continue;
                }

                $id = ($not ? '-' : '+') . $filterKey;
                $filters[$id] ??= ['key' => $filterKey, 'values' => [], 'not' => $not];
                $filters[$id]['values'][] = $value;
            }
        }

        // Trap's own: a repeated one takes any of the values, buggregator/server the first
        $list = static fn(string $key): array => \array_values(\array_unique(\array_filter(
            $params[$key] ?? [],
            static fn(string $value): bool => $value !== '',
        )));
        $from = self::time($one('from'));
        $until = self::time($one('to'));
        // Bounded so that the offset of a page stays an int
        $limit = \max(0, \min((int) $one('limit'), 1_000_000));
        // As buggregator/server: an offset wins over a page
        $offset = $one('offset') === ''
            ? \max(0, \min((int) $one('page'), 1_000_000) - 1) * $limit
            : \max(0, (int) $one('offset'));

        return new self(
            types: $list('type'),
            projects: $list('project'),
            // The window only without bounds of its own, as in buggregator/server
            since: $from === null && $until === null ? self::since($one('window')) : $from,
            filters: \array_values($filters),
            words: self::words($one('q')),
            limit: $limit,
            offset: $offset,
            until: $until,
            after: $after,
            match: $match,
        );
    }

    /**
     * @param string|null $window A period till now as `15m`, `1h` or `7d`; all the time when null, `all`
     *        or not such a period.
     */
    public static function since(?string $window): ?float
    {
        if ($window === null || \preg_match('/^(\d+)([mhd])$/', $window, $m) !== 1) {
            return null;
        }

        $seconds = (float) $m[1] * (float) ['m' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
        if ($seconds <= 0.0) {
            // `0d` is no window, as in buggregator/server: else nothing would be in it
            return null;
        }

        return \microtime(true) - \min($seconds, (float) self::MAX_SPAN);
    }

    /**
     * The parameters of a raw query string as written: unlike PHP's own parsing, every value of a repeated key, and
     * `not.level` with its dot.
     *
     * @return array<non-empty-string, list<string>>
     */
    public static function params(string $query): array
    {
        $params = [];
        foreach (\explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $at = \strpos($pair, '=');
            $name = \urldecode($at === false ? $pair : \substr($pair, 0, $at));
            // Not a filter: a numeric key would turn into an integer one
            \is_numeric($name) || $name === ''
                or $params[$name][] = $at === false ? '' : \urldecode(\substr($pair, $at + 1));
        }

        /** @var array<non-empty-string, list<string>> */
        return $params;
    }

    /**
     * A bound of `from` or `to`, as buggregator/server reads it: Unix seconds, RFC 3339, or a date with or without
     * a time in UTC; none for another value, a date that does not exist, or a time before 1970.
     */
    public static function time(string $value): ?float
    {
        $value = \trim($value);
        if (\is_numeric($value)) {
            $time = (float) $value;

            return $time > 0 && \is_finite($time) ? $time : null;
        }

        $date = '/^(\d{4}-\d\d-\d\d)(?:(T\d\d:\d\d:\d\d(?:\.\d+)?)(Z|[+-]\d\d:\d\d)?)?$/';
        try {
            return \preg_match($date, $value, $m, \PREG_UNMATCHED_AS_NULL) === 1
                ? Cursor::parse(\implode('', [$m[1], $m[2] ?? 'T00:00:00', $m[3] ?? 'Z']))->time
                : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The same query of events of any type.
     */
    public function anyType(): self
    {
        return new self(
            projects: $this->projects,
            since: $this->since,
            filters: $this->filters,
            words: $this->words,
            limit: $this->limit,
            offset: $this->offset,
            until: $this->until,
            after: $this->after,
            match: $this->match,
        );
    }

    /**
     * The same query with another limit.
     *
     * @param int<0, max> $limit
     */
    public function limited(int $limit): self
    {
        return new self(
            types: $this->types,
            projects: $this->projects,
            since: $this->since,
            filters: $this->filters,
            words: $this->words,
            limit: $limit,
            offset: $this->offset,
            until: $this->until,
            after: $this->after,
            match: $this->match,
        );
    }

    /**
     * @param iterable<Event> $events From the newest to the oldest one.
     * @return list<Event> The events of the query, in the same order, from the offset and up to the limit.
     */
    public function select(iterable $events): array
    {
        return $this->page($events, false)[0];
    }

    /**
     * @param iterable<Event> $events From the newest to the oldest one.
     * @param bool $tell Whether to look past the limit for one more event; else the answer never tells of more.
     * @return array{list<Event>, bool} The events of {@see self::select()}, and whether the limit left out more.
     */
    public function page(iterable $events, bool $tell = true): array
    {
        $result = [];
        $skip = $this->offset;
        foreach ($events as $event) {
            if ($this->since !== null && $event->timestamp < $this->since) {
                break;
            }

            if (!$this->matches($event)) {
                continue;
            }

            if ($skip > 0) {
                --$skip;
                continue;
            }

            if ($this->limit > 0 && \count($result) === $this->limit) {
                return [$result, true];
            }

            $result[] = $event;
            if (!$tell && \count($result) === $this->limit) {
                break;
            }
        }

        return [$result, false];
    }

    /**
     * The events of the query in the order of their changes, the oldest change first, as a reader by cursor takes
     * them; the offset is not for it.
     *
     * @param iterable<Record> $records In the order of the changes, as {@see EventStore::inChangeOrder()} gives them.
     * @return array{list<Record>, bool} Up to the limit, and whether the limit left out more.
     */
    public function oldest(iterable $records): array
    {
        $result = [];
        foreach ($records as $record) {
            if (!$this->matches($record->event)) {
                continue;
            }

            if ($this->limit > 0 && \count($result) === $this->limit) {
                return [$result, true];
            }

            $result[] = $record;
        }

        return [$result, false];
    }

    /**
     * @param non-empty-string|null $skipKey A filter key to leave out.
     */
    public function matches(Event $event, ?string $skipKey = null): bool
    {
        if ($this->types !== [] && !\in_array($event->type, $this->types, true)
            || $this->projects !== [] && !\in_array($event->projectKey(), $this->projects, true)
            || $this->since !== null && $event->timestamp < $this->since
            || $this->until !== null && $event->timestamp > $this->until
            || $this->after?->takesEvent($event) === false
        ) {
            return false;
        }

        foreach ($this->filters as $filter) {
            if ($filter['key'] === $skipKey) {
                continue;
            }

            $values = \array_map(
                static fn(string $value): string => Facets::normalize($filter['key'], $value),
                $event->facets[$filter['key']] ?? [],
            );
            $hit = \array_intersect($filter['values'], $values) !== [];
            if ($hit === $filter['not']) {
                return false;
            }
        }

        $text = $this->words === [] ? '' : self::searchText($event);
        foreach ($this->words as $word) {
            if (!\str_contains($text, $word)) {
                return false;
            }
        }

        // Last: it may render the text view of the event
        return $this->match === null || ($this->match)($event);
    }

    /**
     * Values of each filter key with the number of the events of the query having them, the most frequent first.
     * The counts of a key leave out its own filter: picking one host still shows the others.
     *
     * @param iterable<Event> $events
     * @return array<non-empty-string, list<array{value: non-empty-string, count: positive-int}>>
     */
    public function facetCounts(iterable $events): array
    {
        // Counted under `:value`: PHP makes a numeric string key, as a release `42`, an integer one
        /** @var array<non-empty-string, array<non-empty-string, positive-int>> $counts */
        $counts = [];
        foreach ($events as $event) {
            foreach ($event->facets as $key => $values) {
                if (!$this->matches($event, $key)) {
                    continue;
                }
                foreach ($values as $value) {
                    $counts[$key][":{$value}"] = ($counts[$key][":{$value}"] ?? 0) + 1;
                }
            }
        }

        $result = [];
        foreach ($counts as $key => $values) {
            $list = [];
            foreach ($values as $value => $count) {
                $list[] = ['value' => \substr($value, 1), 'count' => $count];
            }
            \usort($list, static fn(array $a, array $b): int => [$b['count'], $a['value']] <=> [$a['count'], $b['value']]);
            /** @var list<array{value: non-empty-string, count: positive-int}> */
            $result[$key] = \array_slice($list, 0, self::FACET_VALUES);
        }
        \ksort($result);

        return $result;
    }

    /**
     * The events of the query per time bucket, with their counts by level. Empty buckets are left out.
     *
     * @param iterable<Event> $events
     * @param int<1, max> $bucket Bucket width in seconds; wider when the events span more than 1440 of them.
     * @return array{bucket: int, data: list<array{t: int, count: int, levels: object}>}
     */
    public function histogram(iterable $events, int $bucket): array
    {
        $selected = [];
        foreach ($events as $event) {
            $this->matches($event) and $selected[] = $event;
        }

        if ($selected !== []) {
            $times = \array_map(static fn(Event $event): float => $event->timestamp, $selected);
            $span = \max($times) - ($this->since ?? \min($times));
            $width = (float) ($bucket * self::MAX_BUCKETS);
            $span > $width and $bucket = (int) \min(\ceil($span / $width) * (float) $bucket, (float) self::MAX_SPAN);
        }

        /** @var array<int, array{t: int, count: int, levels: array<string, int>}> $buckets */
        $buckets = [];
        foreach ($selected as $event) {
            $t = (int) \floor($event->timestamp / (float) $bucket) * $bucket;
            $buckets[$t] ??= ['t' => $t, 'count' => 0, 'levels' => []];
            ++$buckets[$t]['count'];
            $level = $event->facets[Facets::LEVEL][0] ?? null;
            $level === null or $buckets[$t]['levels'][$level] = ($buckets[$t]['levels'][$level] ?? 0) + 1;
        }
        \ksort($buckets);

        return [
            'bucket' => \max(1, $bucket),
            'data' => \array_values(\array_map(
                static fn(array $b): array => ['t' => $b['t'], 'count' => $b['count'], 'levels' => (object) $b['levels']],
                $buckets,
            )),
        ];
    }

    /**
     * @return list<non-empty-string>
     */
    private static function words(string $search): array
    {
        /** @var list<non-empty-string>|false $words */
        $words = \preg_split('/\s+/u', self::lower(\trim($search)), -1, \PREG_SPLIT_NO_EMPTY);
        return \array_values(\array_unique($words === false ? [] : $words));
    }

    /**
     * The UI folds the case of any letter: `Ошибка` finds `ошибка` live, and must after a reload too.
     */
    private static function lower(string $text): string
    {
        return \function_exists('mb_strtolower') ? \mb_strtolower($text, 'UTF-8') : \strtolower($text);
    }

    /**
     * What the search finds an event by: the `message` and `channel` of its payload and the keys and values of
     * its `context` and `extra`, as a Monolog record has them. A Sentry event has `extra` too, and its message as
     * a string or as the `formatted` text and the template of a `message` or `logentry` object;
     * an event without these fields matches no search. Security reports are found by their type, page,
     * directive, blocked resource, file and message. A {@see Searchable} payload, as an HTML page, is found
     * by its own search text; another one with a preview by the fields of what its card shows.
     */
    private static function searchText(Event $event): string
    {
        if ($event->payload instanceof Searchable) {
            return $event->payload->searchText();
        }

        $payload = $event->payload instanceof Previewable ? $event->payload->preview() : $event->payload;
        if (!\is_array($payload)) {
            return '';
        }

        $parts = [];
        if ($event->type === 'csp') {
            /** @var mixed $report */
            foreach (\is_array($payload['reports'] ?? null) ? $payload['reports'] : [] as $report) {
                foreach (['type', 'url', 'directive', 'blocked', 'source_file', 'message'] as $key) {
                    /** @var mixed $value */
                    $value = \is_array($report) ? $report[$key] ?? null : null;
                    \is_string($value) and $parts[] = $value;
                }
            }

            return self::lower(\implode("\n", $parts));
        }

        foreach (['message', 'channel'] as $key) {
            \is_scalar($payload[$key] ?? null) and $parts[] = (string) $payload[$key];
        }
        foreach (['message', 'logentry'] as $key) {
            /** @var mixed $entry */
            $entry = $payload[$key] ?? null;
            if (!\is_array($entry)) {
                continue;
            }
            foreach (['formatted', 'message'] as $field) {
                \is_scalar($entry[$field] ?? null) and $parts[] = (string) $entry[$field];
            }
        }
        self::flatten([$payload['context'] ?? null, $payload['extra'] ?? null], $parts);

        return self::lower(\implode("\n", $parts));
    }

    /**
     * @param list<string> $parts
     * @param-out list<string> $parts
     */
    private static function flatten(mixed $value, array &$parts, int $depth = 0): void
    {
        if (\is_scalar($value)) {
            $parts[] = (string) $value;
            return;
        }

        if (!\is_array($value) || $depth > 8) {
            return;
        }

        /** @var mixed $item */
        foreach ($value as $key => $item) {
            \is_string($key) and $parts[] = $key;
            self::flatten($item, $parts, $depth + 1);
        }
    }
}
