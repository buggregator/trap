<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\View\EventViews;

/**
 * The values of the fields of the matching events with their counts, the most frequent first: what `where` of
 * `events_list` can narrow the events to.
 *
 * @internal
 *
 * @psalm-type FacetValue = array{value: scalar, count: int<1, max>}
 * @psalm-type Facet = array{values: list<FacetValue>, distinct: int<1, max>}
 */
final class EventFacets implements Tool
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 100;

    /** The facets besides the fields of `where`: the filter takes them as arguments of their own. */
    private const OWN = ['type', 'project'];

    public function __construct(
        private readonly EventStore $store,
        private readonly EventViews $views,
        private readonly EventFilterArguments $filters,
        private readonly Scan $scan,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'events_facets';
    }

    #[\Override]
    public function title(): string
    {
        return 'Count event values';
    }

    #[\Override]
    public function description(): string
    {
        return 'Counts the values of the events Trap has caught that match a filter: by `type`, `project` and each '
            . 'field `where` filters by, the most frequent values first, each with the number of events that '
            . 'have it. Use it to see what there is before listing: which levels, channels, exception types or '
            . 'mail recipients occur and how often. Pass a value to `events_list` as `type`, `project` or in '
            . '`where` to list its events: `type` and `project` are counted as written, field values as `where` '
            . 'matches them, in any case, so one passed back lists its `count`; a value with `*` is a pattern in '
            . '`where` and may match more. Takes the '
            . 'filter of `events_list`. The fields by type: ' . $this->filters->fieldsHelp() . '. '
            . \sprintf(
                'A call stops counting after %s seconds, as a text search over many large events may take longer: '
                . 'then `complete` is false and the counts are of the events checked so far.',
                \round($this->scan->budget, 3),
            );
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                ...$this->filters->schema(),
                'fields' => [
                    'anyOf' => [
                        ['type' => 'string'],
                        ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
                    ],
                    'description' => 'The facets to count: `type`, `project` or field names of `where`. All of '
                        . 'them when omitted.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'The most values of each facet; `distinct` tells how many there are.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        return [
            'type' => 'object',
            'properties' => [
                'total' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The matching events.'],
                'facets' => [
                    'type' => 'object',
                    'description' => 'By facet name; a facet no matching event has is left out.',
                    'additionalProperties' => [
                        'type' => 'object',
                        'properties' => [
                            'values' => [
                                'type' => 'array',
                                'description' => 'The most frequent first; equal counts by value.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'value' => ['type' => ['string', 'number', 'boolean']],
                                        'count' => [
                                            'type' => 'integer',
                                            'minimum' => 1,
                                            'description' => 'The matching events that have the value.',
                                        ],
                                    ],
                                    'required' => ['value', 'count'],
                                    'additionalProperties' => false,
                                ],
                            ],
                            'distinct' => [
                                'type' => 'integer',
                                'minimum' => 1,
                                'description' => 'The different values, the ones past `limit` too.',
                            ],
                        ],
                        'required' => ['values', 'distinct'],
                        'additionalProperties' => false,
                    ],
                ],
                'complete' => [
                    'type' => 'boolean',
                    'description' => 'False when the call ran out of time before checking all the events.',
                ],
            ],
            'required' => ['total', 'facets', 'complete'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{total: int<0, max>, facets: non-empty-array<non-empty-string, Facet>|\stdClass, complete: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        $filter = $this->filters->parse($arguments);
        $limit = Arguments::integer($arguments, 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        $wanted = $this->wanted($arguments);

        /** @var array<non-empty-string, non-empty-array<string, array{value: scalar, count: int<1, max>, spellings: list<string>}>> $counts */
        $counts = [];
        $total = 0;
        // An event changed while the walk was suspended counts as it is now: there is no cursor to bring it later
        $walk = $this->scan->walk($this->store, $this->store->changedSince(0), latest: true);
        foreach ($walk as $record) {
            if (!$filter->matches($record)) {
                continue;
            }

            ++$total;
            $event = $record->event;
            $facets = ['type' => $event->type, 'project' => $event->projectKey()] + $this->views->fields($event);
            foreach ($facets as $name => $values) {
                if ($wanted !== null && !\in_array($name, $wanted, true)) {
                    continue;
                }

                // A value a field lists twice is one event all the same
                $seen = [];
                foreach (\is_array($values) ? $values : [$values] as $value) {
                    $key = \in_array($name, self::OWN, true) ? (string) $value : self::key($value);
                    if ($seen[$key] ?? false) {
                        continue;
                    }
                    $seen[$key] = true;
                    $entry = $counts[$name][$key] ?? ['value' => $value, 'count' => 0, 'spellings' => []];
                    ++$entry['count'];
                    \is_string($value) and $entry['spellings'][] = $value;
                    $counts[$name][$key] = $entry;
                }
            }
        }

        $facets = [];
        foreach ($counts as $name => $entries) {
            $facets[$name] = self::facet($entries, $limit, strip: !\in_array($name, self::OWN, true));
        }

        // An empty array is encoded as a JSON list, not as the object the schema declares
        return [
            'total' => $total,
            'facets' => $facets === [] ? new \stdClass() : $facets,
            'complete' => $walk->getReturn() === null,
        ];
    }

    /**
     * Values {@see Wildcard} matches alike count as one: strings folded as PCRE folds them without and with `u`,
     * less one final line break, which `$` passes over. A number keeps its own key: `where` takes it for a number.
     */
    private static function key(bool|int|float|string $value): string
    {
        if (!\is_string($value)) {
            // No field holds a boolean: `where` takes none
            return "\0" . \var_export((float) $value, true);
        }

        // CSP reports and profile names keep their strings as sent, a final line break too
        \str_ends_with($value, "\n") and $value = \substr($value, 0, -1);

        return \mb_check_encoding($value, 'UTF-8') ? \mb_convert_case($value, \MB_CASE_FOLD_SIMPLE, 'UTF-8') : \strtolower($value);
    }

    /**
     * @param non-empty-array<string, array{value: scalar, count: int<1, max>, spellings: list<string>}> $entries
     *
     * @param bool $strip Whether `where` matches the values, which takes one final line break as none.
     *
     * @return Facet
     */
    private static function facet(array $entries, int $limit, bool $strip): array
    {
        $values = [];
        foreach ($entries as $entry) {
            $value = $entry['value'];
            if ($entry['spellings'] !== []) {
                // The spelling most events have; the first seen among equals
                $spellings = \array_count_values($entry['spellings']);
                $value = (string) \array_search(\max($spellings), $spellings, true);
                // Without the final line break the value matches the spellings with it too; `where` takes no empty one
                $strip && $value !== "\n" && \str_ends_with($value, "\n") and $value = \substr($value, 0, -1);
            }
            $values[] = ['value' => $value, 'count' => $entry['count']];
        }

        \usort(
            $values,
            static fn(array $a, array $b): int => $b['count'] <=> $a['count'] ?: \strcmp((string) $a['value'], (string) $b['value']),
        );

        return ['values' => \array_slice($values, 0, $limit), 'distinct' => \count($values)];
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return list<string>|null Null for all the facets.
     *
     * @throws \InvalidArgumentException
     */
    private function wanted(array $arguments): ?array
    {
        if (!\array_key_exists('fields', $arguments)) {
            return null;
        }

        $fields = Arguments::strings($arguments, 'fields');
        // Event types share fields, as `trace_id`
        $known = \array_unique([...self::OWN, ...\array_merge(...\array_values($this->views->fieldNames()))]);
        foreach ($fields as $field) {
            \in_array($field, $known, true) or throw new \InvalidArgumentException(\sprintf(
                'Unknown facet `%s` in `fields`; known: %s.',
                $field,
                \implode(', ', $known),
            ));
        }

        return $fields;
    }
}
