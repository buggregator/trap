<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\TextSearch;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Telemetry\View\SpanCondition;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Support\Match\Wildcard;

/**
 * The arguments of the {@see TraceFilter} of `traces_list` and `traces_wait`: the trace filter of the MCP contract.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Mcp
 */
final class TraceFilterArguments
{
    /** The arguments of the filter, in the order of the input schema. */
    public const ARGUMENTS = [
        'trace_id', 'project', 'source', 'has_errors', 'n_plus_one', 'service', 'name', 'min_duration_ms', 'spans',
        'min_spans', 'has_root', 'from', 'to', 'search', 'regex',
    ];

    /**
     * @return array<non-empty-string, array<non-empty-string, mixed>> Properties of the input schema.
     */
    public static function schema(): array
    {
        $strings = static fn(string $description): array => [
            'description' => $description,
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'minItems' => 1],
            ],
        ];

        return [
            'trace_id' => $strings('Only these traces, by their ID in any case.'),
            'project' => $strings(\sprintf(
                'Only the part of every trace sent to this project or to any of these projects; data sent without '
                . 'a project belongs to `%s`. A row sums up only that part.',
                Event::DEFAULT_PROJECT,
            )),
            'source' => [
                'type' => 'string',
                'enum' => TraceFilter::SOURCES,
                'description' => 'Only the traces with a part sent by a Sentry SDK (`sentry`) or over OTLP (`otel`).',
            ],
            'has_errors' => [
                'type' => 'boolean',
                'default' => false,
                'description' => 'Only the traces whose `error_count` is above 0: a failed span or transaction, a '
                    . 'Sentry error of the trace, or a log line of it of the level `error` or `fatal`.',
            ],
            'n_plus_one' => [
                'type' => 'boolean',
                'default' => false,
                'description' => 'Only the traces with a group of repeated queries (N+1).',
            ],
            'service' => $strings(
                'Only the traces with a part of this service or of any of these services; in any case, with `*` '
                . 'for any characters. `*` also takes a trace without services.',
            ),
            'name' => [
                'type' => 'string',
                'minLength' => 1,
                'description' => 'Only the traces whose `transaction_name` matches this, in any case, with `*` for '
                    . 'any characters, such as `GET /api/*`.',
            ],
            'min_duration_ms' => [
                'type' => 'number',
                'minimum' => 0,
                'description' => 'Only the traces that last this many milliseconds or longer, the whole trace; a '
                    . 'trace of unknown duration does not match.',
            ],
            'spans' => self::spansSchema(),
            'min_spans' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'Only the traces of at least this many spans and transactions (`span_count`).',
            ],
            'has_root' => [
                'type' => 'boolean',
                'description' => '`true`: only the traces whose root transaction has arrived, a sign that the '
                    . 'service is done with the request; `false`: only those still without it.',
            ],
            'from' => Time::schema('Only the traces last changed at this time or later.'),
            'to' => Time::schema('Only the traces last changed at this time or earlier.'),
            ...TextSearch::schema(
                'traces with spans whose names (a Sentry span is named `op: description`), status messages, '
                . 'attributes, events (such as an exception) or resource attributes',
            ),
        ];
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @param float $now Unix time in seconds the durations of `from` and `to` count back from.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArguments(array $arguments, float $now): TraceFilter
    {
        $time = Time::range($arguments, $now);
        /** @var mixed $name */
        $name = $arguments['name'] ?? null;
        $name === null || \is_string($name) && $name !== ''
            or throw new \InvalidArgumentException('`name` must be a non-empty string.');
        $source = isset($arguments['source']) ? Arguments::choice($arguments, 'source', TraceFilter::SOURCES) : null;
        /** @var mixed $hasRoot */
        $hasRoot = $arguments['has_root'] ?? null;
        $hasRoot === null || \is_bool($hasRoot) or throw new \InvalidArgumentException('`has_root` must be a boolean.');
        /** @var list<non-empty-string> $projects */
        $projects = Arguments::strings($arguments, 'project', nonEmpty: true);
        /** @var list<non-empty-string> $traceIds */
        $traceIds = \array_map(\strtolower(...), Arguments::strings($arguments, 'trace_id', nonEmpty: true));

        return new TraceFilter(
            projects: \array_values(\array_unique($projects)),
            traceIds: $traceIds,
            source: $source,
            hasErrors: Arguments::boolean($arguments, 'has_errors'),
            nPlusOne: Arguments::boolean($arguments, 'n_plus_one'),
            time: $time,
            services: \array_map(Wildcard::compile(...), Arguments::strings($arguments, 'service', nonEmpty: true)),
            name: $name === null ? null : Wildcard::compile($name),
            minDuration: Arguments::number($arguments, 'min_duration_ms'),
            spans: SpanCondition::fromArguments($arguments),
            minSpans: Arguments::integer($arguments, 'min_spans', 1),
            hasRoot: $hasRoot,
            search: TextSearch::fromArguments($arguments),
            failedOnly: Arguments::boolean($arguments, 'errors_only'),
        );
    }

    /**
     * @return array<non-empty-string, mixed> The property of the input schema.
     */
    private static function spansSchema(): array
    {
        $value = ['anyOf' => [['type' => 'string', 'minLength' => 1], ['type' => 'number']]];
        $match = ['anyOf' => [$value, ['type' => 'array', 'items' => $value, 'minItems' => 1]]];
        $choice = static fn(array $values): array => ['anyOf' => [
            ['type' => 'string', 'enum' => $values],
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values], 'minItems' => 1],
        ]];
        $condition = [
            'type' => 'object',
            'properties' => [
                'op' => $match,
                'description' => $match,
                'service_name' => $match,
                'source' => $choice(SpanCondition::CHOICES['source']),
                'peer_type' => $choice(SpanCondition::CHOICES['peer_type']),
                'is_error' => ['type' => 'boolean'],
                'attributes' => [
                    'type' => 'object',
                    'minProperties' => 1,
                    'additionalProperties' => $match,
                ],
            ],
            'minProperties' => 1,
            'additionalProperties' => false,
        ];

        return [
            'description' => 'Only the traces where each condition is met by a span, every transaction included, the root too; two '
                . 'conditions may be met by the same span. A condition holds fields of a span of `trace_get`, all of '
                . 'which the span must match: `op`, `description` (an OpenTelemetry span\'s name), `service_name`, '
                . '`source` (`sentry`, `otel`), `peer_type` (`db`, `http`, `cache`, `queue`, `unknown`), `is_error` '
                . 'and `attributes`, an object of attribute values. A string matches the whole value in any case, '
                . 'with `*` for any characters; a number an equal number; a list any of its values. Such as '
                . '`[{"op": "http.server", "description": "POST /checkout"}, {"op": "db*", "attributes": '
                . '{"db.system": "mysql"}}]`.',
            'anyOf' => [$condition, ['type' => 'array', 'items' => $condition, 'minItems' => 1]],
        ];
    }
}
