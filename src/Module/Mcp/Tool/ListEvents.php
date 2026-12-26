<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Server\Event\View\TextCache;

/**
 * The events added or updated after a cursor that match a filter, with a summary line and the fields each.
 *
 * @internal
 *
 * @psalm-type ListedEvent = array{
 *     uuid: non-empty-string,
 *     type: non-empty-string,
 *     project: non-empty-string,
 *     timestamp: float,
 *     is_pinned: bool,
 *     is_sticky?: true,
 *     replace_key?: non-empty-string,
 *     summary: non-empty-string,
 *     fields?: array<non-empty-string, scalar|list<scalar>>,
 *     text?: string,
 * }
 */
final class ListEvents implements RenamedTool
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 200;

    /** Characters of the text of each event with `include: text` when the client sets no limit. */
    public const DEFAULT_TEXT_LENGTH = 2_000;

    /** Characters of the text of each event with `include: text` at most; `event_get` gives more. */
    public const MAX_TEXT_LENGTH = 50_000;

    /** Characters of the texts of all the events of a response at most. */
    public const MAX_TOTAL_TEXT_LENGTH = 500_000;

    public function __construct(
        private readonly EventStore $store,
        private readonly EventViews $views,
        private readonly TextCache $texts,
        private readonly EventFilterArguments $filters,
        private readonly Scan $scan,
    ) {}

    /**
     * The events of a result as `list_events` gave them before the MCP contract: `id`, an ISO 8601 `time`,
     * `sticky` and `pinned` only when true.
     *
     * @param array<array-key, mixed> $result Of `events_list` or `events_wait`.
     *
     * @return array<array-key, mixed>
     */
    public static function oldResult(array $result): array
    {
        /** @var list<ListedEvent> $events */
        $events = $result['events'] ?? [];
        $result['events'] = \array_map(static function (array $event): array {
            $old = [
                'id' => $event['uuid'],
                'type' => $event['type'],
                'project' => $event['project'],
                'time' => Time::format($event['timestamp']),
                'summary' => $event['summary'],
            ];
            isset($event['replace_key']) and $old['replace_key'] = $event['replace_key'];
            isset($event['is_sticky']) and $old['sticky'] = true;
            $event['is_pinned'] and $old['pinned'] = true;
            isset($event['fields']) and $old['fields'] = $event['fields'];
            isset($event['text']) and $old['text'] = $event['text'];

            return $old;
        }, $events);

        return $result;
    }

    #[\Override]
    public function name(): string
    {
        return 'events_list';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('list_events', result: self::oldResult(...));
    }

    #[\Override]
    public function title(): string
    {
        return 'List events';
    }

    #[\Override]
    public function description(): string
    {
        return 'Lists the events Trap has caught from the running application: dumps, logs, exceptions, mails, '
            . 'HTTP requests and profiles. They are the events the web UI shows. Returns the events added or '
            . 'updated after the `since` cursor, oldest first, each with a UUID, a one-line summary and its fields, '
            . 'and a new opaque `cursor`. To see only what the application sends from now on, call it with '
            . '`limit: 0` for the cursor of now, run the code, then call it again with `since` set to that cursor, '
            . 'or call `events_wait` with it to wait until the events arrive. When `has_more` is '
            . 'true, call again with the returned cursor to get the rest. Narrow the list in one call: by `type`, '
            . '`project`, time (`from`, `to`, such as `5m` for the last five minutes), text (`search`, `regex`) '
            . 'and fields (`where`). The fields by type: ' . $this->filters->fieldsHelp() . '. `order: newest` '
            . 'gives the latest events first. Read an event in full with `event_get`, or get the texts of all the '
            . 'listed ones with `include: text`. Traces, Sentry transactions among them, are not events: read '
            . 'them with `traces_list`; neither is Sentry user feedback: read it with `list_feedback`, nor are cron '
            . 'check-ins: read them with `list_crons`, nor are Sentry and OpenTelemetry logs: `logs_list` reads them '
            . 'along with the Monolog records. '
            . self::budgetHelp($this->scan->budget);
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'The opaque `cursor` of a previous call: only the events changed after it. '
                        . 'All the events when omitted or empty, and for a cursor of an earlier run of Trap; a cursor '
                        . 'of another stream, as of `traces_list`, fails the call.',
                ],
                ...$this->filters->schema(),
                'order' => [
                    'type' => 'string',
                    'enum' => ['oldest', 'newest'],
                    'default' => 'oldest',
                    'description' => '`oldest`: the oldest change first, to page with `cursor`. `newest`: the '
                        . 'latest `limit` events, newest first; `has_more` tells that older ones were left out, '
                        . 'and `cursor` still gives only the events changed after this call.',
                ],
                'include' => [
                    'type' => 'string',
                    'enum' => ['summary', 'text'],
                    'default' => 'summary',
                    'description' => \sprintf(
                        '`text` adds to each event its full text, as `event_get` shows it, cut to `max_length`. '
                        . 'The texts of a response take %d characters at most: the events past that are left '
                        . 'to the next call, as past `limit`.',
                        self::MAX_TOTAL_TEXT_LENGTH,
                    ),
                ],
                'max_length' => MaxLength::schema(
                    self::DEFAULT_TEXT_LENGTH,
                    'With `include: text`, the most characters of the text of each event; a longer text is cut '
                    . 'with a notice. Read the rest of a text with `event_get`.',
                    self::MAX_TEXT_LENGTH,
                ),
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'The most events to return. `0` returns no events, only the `cursor` of the '
                        . 'latest change, to read or wait for the events after it; it takes no other argument.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $scalar = ['type' => ['string', 'number', 'boolean']];

        return [
            'type' => 'object',
            'properties' => [
                'events' => [
                    'type' => 'array',
                    'description' => 'Oldest change first; newest first with `order: newest`.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'uuid' => ['type' => 'string', 'description' => 'The UUID to pass to `event_get`.'],
                            'type' => ['type' => 'string'],
                            'project' => ['type' => 'string'],
                            'timestamp' => [
                                'type' => 'number',
                                'description' => 'When the event was caught: Unix seconds, the microseconds as '
                                    . 'the fraction. Passed back as `from` or `to`, it takes this event in.',
                            ],
                            'is_pinned' => [
                                'type' => 'boolean',
                                'description' => 'Whether the event is pinned: a clear keeps it. A pin or unpin '
                                    . 'does not list the event again.',
                            ],
                            'is_sticky' => [
                                'type' => 'boolean',
                                'description' => 'Present when the event came marked to stay on top of the web UI list.',
                            ],
                            'replace_key' => [
                                'type' => 'string',
                                'description' => 'The key the event is updated in place by: an event of the same type '
                                    . 'and key takes its place, and the event is listed again.',
                            ],
                            'summary' => ['type' => 'string'],
                            'fields' => [
                                'type' => 'object',
                                'description' => 'The fields to filter by with `where`; absent when the event has none.',
                                'additionalProperties' => [
                                    'anyOf' => [$scalar, ['type' => 'array', 'items' => $scalar]],
                                ],
                            ],
                            'text' => ['type' => 'string', 'description' => 'The full text, with `include: text`.'],
                        ],
                        'required' => ['uuid', 'type', 'project', 'timestamp', 'is_pinned', 'summary'],
                        'additionalProperties' => false,
                    ],
                ],
                'cursor' => ['type' => 'string', 'description' => 'The `since` of the next call.'],
                'has_more' => [
                    'type' => 'boolean',
                    'description' => 'Whether more matching events wait for the next call; with `order: newest`, '
                        . 'whether older matching events were left out. Also true when the texts of `include: text` '
                        . 'filled the response before `limit`, and when the call ran out of time before checking '
                        . 'all the events.',
                ],
            ],
            'required' => ['events', 'cursor', 'has_more'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{events: list<ListedEvent>, cursor: non-empty-string, has_more: bool}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        $limit = Arguments::integer($arguments, 'limit', 0, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        if ($limit === 0) {
            $other = \array_diff(\array_map(\strval(...), \array_keys($arguments)), ['limit']);
            $other === [] or throw new \InvalidArgumentException(\sprintf(
                '`limit: 0` returns only the cursor of the latest change and takes no other argument; got `%s`.',
                \implode('`, `', $other),
            ));

            return [
                'events' => [],
                'cursor' => Cursor::encode(Cursor::EVENTS, $this->store->id, $this->store->cursor()),
                'has_more' => false,
            ];
        }

        $since = Cursor::since($arguments, Cursor::EVENTS, $this->store->id, $this->store->cursor());
        $filter = $this->filters->parse($arguments);
        $newest = Arguments::choice($arguments, 'order', ['oldest', 'newest']) === 'newest';
        $text = Arguments::choice($arguments, 'include', ['summary', 'text']) === 'text';
        $maxLength = MaxLength::fromArguments($arguments, self::DEFAULT_TEXT_LENGTH, self::MAX_TEXT_LENGTH);

        $page = $this->collect($since, $filter, $limit, $text ? $maxLength : null, $newest);

        return [
            'events' => $page['events'],
            'cursor' => Cursor::encode(Cursor::EVENTS, $this->store->id, $page['cursor']),
            'has_more' => $page['has_more'],
        ];
    }

    /**
     * The matching events changed after a cursor, as {@see self::call()} lists them.
     *
     * @param int<0, max> $since
     * @param int<0, max> $limit
     * @param int<0, max>|null $maxLength Characters of the text of each event; no text when null.
     * @param float|null $budget Seconds to check events for, when fewer than the {@see Scan} budget.
     * @param (\Closure(): bool)|null $stop Whether to stop checking events before the time runs out.
     * @param CollectMemo|null $memo Of the earlier calls with the same filter and `$maxLength`.
     *
     * @return array{events: list<ListedEvent>, cursor: int<0, max>, has_more: bool, unchecked: bool}
     *         `unchecked`: the time ran out, or `$stop` said so, before all the events were checked.
     */
    public function collect(
        int $since,
        EventFilter $filter,
        int $limit,
        ?int $maxLength,
        bool $newest = false,
        ?float $budget = null,
        ?\Closure $stop = null,
        ?CollectMemo $memo = null,
    ): array {
        $cursor = $this->store->cursor();
        $records = $this->store->changedSince($since);
        $newest and $records = \array_reverse($records);
        $events = [];
        $hasMore = false;
        $last = 0;
        $textLength = 0;
        $describe = fn(Record $record): array => $this->describe($record, $maxLength);
        $walk = $this->scan->walk($this->store, $records, $budget, $stop);
        foreach ($walk as $record) {
            if (!($memo === null ? $filter->matches($record) : $memo->matches($record, $filter))) {
                continue;
            }

            $event = match (true) {
                \count($events) === $limit => null,
                $memo === null => $describe($record),
                default => $memo->describe($record, $describe),
            };
            $textLength += \mb_strlen($event['text'] ?? '');
            if ($event === null || ($events !== [] && $textLength > self::MAX_TOTAL_TEXT_LENGTH)) {
                $hasMore = true;
                // The rest comes with the next call, which takes the last listed change as its cursor;
                // the older events left out by `newest` never come, so the cursor stays at the latest change
                $newest or $cursor = $last;
                break;
            }

            $last = $record->seq;
            // Not memoized: a pin leaves the record as it is
            $event['is_pinned'] = $this->store->isPinned($record->event->uuid);
            $events[] = $event;
        }

        $unchecked = $hasMore ? null : $walk->getReturn();
        if ($unchecked !== null) {
            $hasMore = true;
            // The records of the snapshot before the unchecked one are all checked
            $newest or $cursor = \max(0, $unchecked->seq - 1);
        }

        $memo?->pass(complete: !$hasMore);

        return ['events' => $events, 'cursor' => $cursor, 'has_more' => $hasMore, 'unchecked' => $unchecked !== null];
    }

    private static function budgetHelp(float $budget): string
    {
        return \sprintf(
            'A call stops checking events after %s seconds, as a text search over many large events may take '
            . 'longer: then `has_more` is true with fewer than `limit` events, and the returned cursor goes on '
            . 'from the first unchecked event. With `order: newest`, call again instead: the texts read so far '
            . 'are kept, so the next search gets further.',
            \round($budget, 3),
        );
    }

    /**
     * @param int<0, max>|null $maxLength Characters of the text to add; no text when null.
     *
     * @return ListedEvent
     */
    private function describe(Record $record, ?int $maxLength): array
    {
        $event = $record->event;
        $result = [
            'uuid' => $event->uuid,
            'type' => $event->type,
            'project' => $event->projectKey(),
            'timestamp' => $event->timestamp,
            // Set on listing: a pin leaves the record, and so the memoized description, as it is
            'is_pinned' => false,
        ];
        $event->sticky and $result['is_sticky'] = true;
        $event->replaceKey === null or $result['replace_key'] = $event->replaceKey;
        $result['summary'] = $this->texts->summary($record);
        $fields = $this->views->fields($event);
        // An empty array is encoded as a JSON list, not as the object the schema declares
        $fields === [] or $result['fields'] = $fields;
        if ($maxLength !== null) {
            [$text, $length] = $this->texts->prefix($record, $maxLength);
            $result['text'] = MaxLength::cut($text, $maxLength, $length);
        }

        return $result;
    }
}
