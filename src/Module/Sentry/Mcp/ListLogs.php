<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogStream;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Server\Event\Event;

/**
 * The {@see LogStream} of `/api/logs` for agents: Monolog records, Sentry logs and OpenTelemetry logs in one list,
 * the newest first, under the filters of {@see LogFilter}.
 *
 * @internal
 */
final class ListLogs implements Tool
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 200;

    public function __construct(
        private readonly LogStream $stream,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'logs_list';
    }

    #[\Override]
    public function title(): string
    {
        return 'List logs';
    }

    #[\Override]
    public function description(): string
    {
        return 'Lists the application logs of every source in one stream, newest first: Monolog records, Sentry logs '
            . 'and OpenTelemetry logs. A line has its `source` (`monolog`, `sentry`, `otel`), a `level` of one '
            . 'vocabulary (`trace`, `debug`, `info`, `warn`, `error`, `fatal`; Monolog `WARNING` is `warn`, `NOTICE` '
            . '`info`, `CRITICAL`, `ALERT` and `EMERGENCY` `fatal`) with the level as sent in `level_name`, the '
            . 'message in `body`, the Monolog `channel` or the `service_name` of a Sentry or OpenTelemetry log, '
            . '`trace_id` and `span_id` when known, and `attributes`: `context` and `extra` of a Monolog record, the '
            . 'attributes of the others as sent, and `timestamp`: Unix seconds, the microseconds as the fraction. The '
            . '`id` of a Monolog line is its event UUID for `event_get`. All the '
            . 'logs of one request: `trace_id`, the ID `trace_get` reads. Narrow by `source`, `level`, `channel`, '
            . '`service`, `trace_id`, `span_id`, `project`, the time (`from`, `to`, such as `15m` for the last 15 '
            . 'minutes) and `search`: every word in the message or in a string or number value of the attributes, '
            . 'not a key; `"quoted text"` is one phrase. `total` counts every matching line; for the older ones, '
            . 'call again with `offset`, and with `to` set to the `timestamp` of the first line of the first call, so '
            . 'that newer lines don\'t shift the pages; a relative `from` goes as the timestamp it stood for then. A '
            . 'line delivered late with an older time still may: the '
            . 'next page then repeats a line, and the late one shows only from the first page. Lines with a null '
            . '`timestamp` come last, and `from` or `to` leaves them out: read them without either.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        $string = ['type' => 'string'];
        $list = static fn(array $values, string $description): array => [
            'description' => $description,
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values], 'minItems' => 1],
            ],
        ];

        return [
            'type' => 'object',
            'properties' => [
                'source' => $list(
                    LogFilter::SOURCES,
                    'Only the lines of this source or of any of these: `monolog`, `sentry`, `otel`; a list or a '
                    . 'comma list.',
                ),
                'level' => $list(
                    LogLine::LEVELS,
                    'Only the lines of this level or of any of these: `trace`, `debug`, `info`, `warn`, `error`, '
                    . '`fatal`; a list or a comma list.',
                ),
                'channel' => $string + ['description' => 'Only the Monolog records of this channel, as sent.'],
                'service' => $string + [
                    'description' => 'Only the Sentry and OpenTelemetry logs of this service, as sent.',
                ],
                'trace_id' => $string + ['description' => 'Only the lines of this trace: the logs of one request.'],
                'span_id' => $string + [
                    'description' => 'Only the lines of this span; it leaves out Monolog records, which have no span.',
                ],
                'search' => $string + [
                    'description' => 'Words that must all occur, in any order, in the message or in a string or '
                        . 'number value of the attributes, not in a key; in any case of Latin letters. '
                        . '`"quoted text"` is one phrase.',
                ],
                'project' => $string + [
                    'description' => \sprintf(
                        'Only the lines of this project; data sent without one belongs to `%s`.',
                        Event::DEFAULT_PROJECT,
                    ),
                ],
                'from' => Time::schema('Only the lines made at this time or later.'),
                'to' => Time::schema('Only the lines made at this time or earlier.'),
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'The most lines to return.',
                ],
                'offset' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'default' => 0,
                    'description' => 'How many of the newest matching lines to skip: the lines of the next page.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $nullableString = ['type' => ['string', 'null']];

        return [
            'type' => 'object',
            'properties' => [
                'logs' => [
                    'type' => 'array',
                    'description' => 'The newest first.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'source' => ['type' => 'string', 'enum' => LogFilter::SOURCES],
                            'id' => [
                                'type' => 'string',
                                'description' => 'Of a Monolog line, its event UUID for `event_get`.',
                            ],
                            'level' => [
                                'type' => 'string',
                                'description' => 'Of the vocabulary, or the level as sent in lower case when it has '
                                    . 'no match there.',
                            ],
                            'level_name' => ['type' => 'string', 'description' => 'The level as sent.'],
                            'body' => ['type' => 'string', 'description' => 'The message.'],
                            'channel' => $nullableString + ['description' => 'Of a Monolog record.'],
                            'service_name' => $nullableString + ['description' => 'Of a Sentry or OpenTelemetry log.'],
                            'trace_id' => $nullableString,
                            'span_id' => $nullableString,
                            'timestamp' => [
                                'type' => ['number', 'null'],
                                'description' => 'When the line was made, for a Monolog record when Trap received it: '
                                    . 'Unix seconds, the microseconds as the fraction; passed back as `from` or `to`, '
                                    . 'it takes this line in. Null when the line was sent without a time, or with one '
                                    . 'before 1970 or past the year 9999.',
                            ],
                            'project' => ['type' => 'string'],
                            'attributes' => [
                                'description' => '`context` and `extra` of a Monolog record; the attributes of a '
                                    . 'Sentry or OpenTelemetry log as sent, null for none.',
                            ],
                        ],
                        'required' => [
                            'source', 'id', 'level', 'level_name', 'body', 'channel', 'service_name', 'trace_id',
                            'span_id', 'timestamp', 'project', 'attributes',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'total' => ['type' => 'integer', 'minimum' => 0, 'description' => 'All the matching lines.'],
            ],
            'required' => ['logs', 'total'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{logs: list<array>, total: int<0, max>}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        $limit = Arguments::integer($arguments, 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        $offset = Arguments::integer($arguments, 'offset') ?? 0;
        $range = Time::range($arguments, \microtime(true));
        $project = \trim(self::string($arguments, 'project'));

        // The period is left to the TimeRange below
        $filter = LogFilter::of(
            new Scope($project === '' ? null : $project),
            self::list($arguments, 'source', LogFilter::SOURCES),
            self::list($arguments, 'level', LogLine::LEVELS),
            self::string($arguments, 'channel'),
            self::string($arguments, 'service'),
            self::string($arguments, 'trace_id'),
            self::string($arguments, 'span_id'),
            self::string($arguments, 'search'),
        );
        \is_string($filter) and throw new \InvalidArgumentException($filter);

        // A line without a listed time goes last, a far future one too: the first line's `timestamp` pins `to`
        $lines = $this->stream->lines($filter);
        $lines = [
            ...\array_filter($lines, static fn(LogLine $line): bool => self::time($line) !== null),
            ...\array_filter($lines, static fn(LogLine $line): bool => self::time($line) === null),
        ];
        if (!$range->isUnbounded()) {
            // In whole microseconds, as a listed timestamp passed back is read: it takes its own line in
            $lines = \array_values(\array_filter(
                $lines,
                static fn(LogLine $line): bool => self::time($line) !== null && $range->contains((float) $line->time),
            ));
        }

        return [
            'logs' => \array_map(self::line(...), \array_slice($lines, $offset, $limit)),
            'total' => \count($lines),
        ];
    }

    private static function line(LogLine $line): array
    {
        $json = $line->json();
        $json['timestamp'] = self::time($line);

        return $json;
    }

    /**
     * The timestamp of a line; null for a line without a time, and for one that no time argument takes, before
     * 1970 or past the year 9999, so that a listed timestamp passed back as `from` or `to` never fails.
     */
    private static function time(LogLine $line): ?float
    {
        return $line->time === null || $line->time < 0.0 || $line->time > Time::MAX_TIMESTAMP
            ? null
            : $line->time;
    }

    /**
     * Reads `source` or `level`: a value, a comma list or a list of values.
     *
     * @param non-empty-list<non-empty-string> $choices
     *
     * @throws \InvalidArgumentException
     */
    private static function list(array $arguments, string $name, array $choices): ?string
    {
        if (!isset($arguments[$name])) {
            return null;
        }

        $values = \array_filter(
            \array_map(\trim(...), \explode(',', \implode(',', Arguments::strings($arguments, $name)))),
            static fn(string $value): bool => $value !== '',
        );
        $unknown = \array_diff(\array_map(\strtolower(...), $values), $choices);
        $values !== [] && $unknown === [] or throw new \InvalidArgumentException(\sprintf(
            '`%s` must name one or more of: %s%s.',
            $name,
            \implode(', ', $choices),
            $unknown === [] ? '' : '; got `' . \implode('`, `', $unknown) . '`',
        ));

        return \implode(',', $values);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function string(array $arguments, string $name): string
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? '';
        \is_string($value) or throw new \InvalidArgumentException("`$name` must be a string.");

        return $value;
    }
}
