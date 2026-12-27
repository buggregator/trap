<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\View\EventMatch;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Server\Event\View\TextCache;
use Buggregator\Trap\Support\Match\FieldValue;
use Buggregator\Trap\Support\Match\TextMatch;

/**
 * Trap's own parts of the event answers and queries, as the MCP tools have them: the summary and the fields of an
 * event; `where[field]=value` on the fields, `search` for words and `match` for a regular expression in the summary
 * or the text view of an event.
 *
 * A value of a field matches as a whole, in any case, with `*` for any characters; a repeated `where` of one field
 * takes any of its values, and an event without the field takes none. The words of `search` all occur, in any order,
 * as parts of words too, in any case of the Latin letters, with `"quoted text"` one phrase; `match` is a PCRE pattern
 * without delimiters, matched in any case.
 *
 * @internal
 */
final class EventViewApi
{
    /**
     * Created with the UI server, before the first event. The store keeps the frames of the events from then on, as
     * for the MCP tools: the text view renders them, else it would be the JSON of the payload.
     */
    public function __construct(
        private readonly EventViews $views,
        private readonly TextCache $texts,
        private readonly EventStore $events,
    ) {
        $events->keepFrames();
    }

    /**
     * @return array{summary: string, fields: object} The fields an object even without one, as JSON has them.
     */
    public function describe(Event $event): array
    {
        $record = $this->events->record($event->uuid);

        return [
            'summary' => $record === null ? $this->views->summary($event) : $this->texts->summary($record),
            'fields' => (object) $this->views->fields($event),
        ];
    }

    /**
     * Takes the conditions out of the parameters, for the rest to be read as they were.
     *
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     * @param-out array<non-empty-string, list<string>> $params
     *
     * @return \Closure(Event): bool|null Null without a condition.
     *
     * @throws \InvalidArgumentException For a field no event type has, an empty value, a search of no word, a pattern
     *         that does not compile, or both `search` and `match`: read as absent, either would widen the query.
     */
    public function take(array &$params): ?\Closure
    {
        $where = [];
        $known = \array_unique(\array_merge(...\array_values($this->views->fieldNames())));
        foreach ($params as $name => $values) {
            if ($name !== 'where' && !\str_starts_with($name, 'where[')) {
                continue;
            }

            // `where[to][]=a`, as `http_build_query()` writes a list, is `where[to]=a`
            \preg_match('/^where\[([^\[\]]*)](?:\[])?$/D', $name, $m) === 1 or throw new \InvalidArgumentException(
                "{$name}: name the field, as where[level]=error",
            );

            unset($params[$name]);
            \in_array($m[1], $known, true) or throw new \InvalidArgumentException(\sprintf(
                '%s: no event has the field `%s`; the fields: %s',
                $name,
                $m[1],
                \implode(', ', $known),
            ));
            foreach ($values as $value) {
                \trim($value) === '' and throw new \InvalidArgumentException("{$name}: empty, leave it out instead");
                $where[$m[1]][] = FieldValue::check($value);
            }
        }

        $match = new EventMatch($this->views, $this->texts, $where, $this->text($params));
        if ($match->isEmpty()) {
            return null;
        }

        return function (Event $event) use ($match): bool {
            $record = $this->events->record($event->uuid);

            return $record !== null && $match->matches($record);
        };
    }

    /**
     * Takes the one value of a parameter out of the parameters.
     *
     * @param array<non-empty-string, list<string>> $params
     * @param-out array<non-empty-string, list<string>> $params
     * @param non-empty-string $name
     *
     * @throws \InvalidArgumentException
     */
    private static function one(array &$params, string $name): ?string
    {
        $values = $params[$name] ?? null;
        unset($params[$name]);
        if ($values === null) {
            return null;
        }

        \count($values) === 1 or throw new \InvalidArgumentException("{$name}: given more than once");
        \trim($values[0]) === '' and throw new \InvalidArgumentException("{$name}: empty, leave it out instead");

        return $values[0];
    }

    /**
     * @param array<non-empty-string, list<string>> $params
     * @param-out array<non-empty-string, list<string>> $params
     *
     * @return TextMatch|null The `search` or the `match`; null without either.
     *
     * @throws \InvalidArgumentException
     */
    private function text(array &$params): ?TextMatch
    {
        $search = self::one($params, 'search');
        $pattern = self::one($params, 'match');

        return match (true) {
            $search !== null && $pattern !== null => throw new \InvalidArgumentException('search, match: give one of them'),
            $search !== null => TextMatch::words($search, 'search'),
            $pattern !== null => TextMatch::regex($pattern, 'match'),
            default => null,
        };
    }
}
