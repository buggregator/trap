<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Sentry\Frontend\Api\ServiceMap;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * The service map of the web UI for an agent: which services call which, from the stored traces.
 *
 * @internal
 */
final class GetServiceMap implements Tool
{
    /** Example traces of an edge */
    public const EDGE_TRACES = 3;

    /** The period without `from` and `to`: the last hour */
    private const DEFAULT_PERIOD = 3600.0;

    public function __construct(
        private readonly TelemetryStore $store,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'service_map_get';
    }

    #[\Override]
    public function title(): string
    {
        return 'Get the service map';
    }

    #[\Override]
    public function description(): string
    {
        return 'Which services call which, from the Sentry and OpenTelemetry traces Trap stores: `nodes`, the '
            . 'services and what they call (databases, caches, queues, external hosts), and `edges`, the calls, each '
            . 'with request and error counts, `error_rate`, requests per minute, average and p95 duration in ms. '
            . \sprintf('Each edge has up to %d example traces, the failed ones first: ', self::EDGE_TRACES)
            . 'read one with `trace_get`. Without `from` and `to` it covers the last hour; `from: 0` alone every stored call.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'project' => [
                    'anyOf' => [
                        ['type' => 'string'],
                        ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
                    ],
                    'description' => \sprintf(
                        'Only the calls and requests sent to these projects; traces sent without one belong to `%s`.',
                        Event::DEFAULT_PROJECT,
                    ),
                ],
                'from' => Time::schema('Only the calls and requests that started at this time or later.'),
                'to' => Time::schema('Only the calls and requests that started at this time or earlier.'),
            ],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $timestamp = ['type' => ['number', 'null'], 'description' => 'Unix seconds.'];
        $count = ['type' => 'integer', 'minimum' => 0];
        $stats = [
            'request_count' => $count,
            'error_count' => $count,
            'error_rate' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            'rpm' => ['type' => 'number', 'minimum' => 0, 'description' => 'Requests per minute of the period.'],
            'avg_duration_ms' => ['type' => ['number', 'null'], 'description' => 'Null without a known duration.'],
            'p95_duration_ms' => ['type' => ['number', 'null'], 'description' => 'Null without a known duration.'],
        ];
        $statNames = \array_keys($stats);

        return [
            'type' => 'object',
            'properties' => [
                'from_timestamp' => ['description' => 'Unix seconds the period starts at.'] + $timestamp,
                'to_timestamp' => ['description' => 'Unix seconds the period ends at.'] + $timestamp,
                'nodes' => [
                    'type' => 'array',
                    'description' => 'The services by name, then what they call by address.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'The service name, or the address called.'],
                            'label' => [
                                'type' => 'string',
                                'description' => 'The `id`; for a database, a cache or a queue with its kind before it, as `DB: pg`.',
                            ],
                            'kind' => ['type' => 'string', 'enum' => ['service', 'external']],
                        ] + $stats,
                        'required' => ['id', 'label', 'kind', ...$statNames],
                        'additionalProperties' => false,
                    ],
                ],
                'edges' => [
                    'type' => 'array',
                    'description' => 'The calls from one node to another, the most frequent first.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'source' => ['type' => 'string', 'description' => 'The `id` of the calling node.'],
                            'target' => ['type' => 'string', 'description' => 'The `id` of the called node.'],
                            'op_type' => [
                                'type' => 'string',
                                'enum' => ['http', 'db', 'cache', 'queue'],
                                'description' => 'What was called.',
                            ],
                        ] + $stats + [
                            'trace_count' => $count + ['description' => 'All the traces with such a call.'],
                            'traces' => [
                                'type' => 'array',
                                'description' => \sprintf(
                                    'Up to %d of them, the failed ones first, then the newest.',
                                    self::EDGE_TRACES,
                                ),
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'trace_id' => ['type' => 'string'],
                                        'timestamp' => ['description' => 'Unix seconds of the earliest call; null when unknown.'] + $timestamp,
                                        'duration_ms' => ['type' => 'number', 'minimum' => 0, 'description' => 'The longest call; 0 when unknown.'],
                                        'is_error' => ['type' => 'boolean', 'description' => 'Whether a call failed.'],
                                    ],
                                    'required' => ['trace_id', 'timestamp', 'duration_ms', 'is_error'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['source', 'target', 'op_type', ...$statNames, 'trace_count', 'traces'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['from_timestamp', 'to_timestamp', 'nodes', 'edges'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    #[\Override]
    public function call(array $arguments): array
    {
        $now = \microtime(true);
        $projects = Arguments::strings($arguments, 'project', nonEmpty: true);
        $range = Time::range($arguments, $now);
        $since = match (true) {
            // No start, as `window: all` of Server: every call, of an unknown start too, and the rates over the
            // time the calls cover rather than since 1970
            $range->from === 0 => null,
            $range->from !== null => $range->from,
            $range->to === null => Time::micros($now - self::DEFAULT_PERIOD),
            default => null,
        };

        return ServiceMap::of(
            $this->store,
            $projects,
            $since,
            $range->to === null ? null : $range->to + 1,
            $since === null ? null : (float) $since / 1e6,
            $range->to === null ? null : (float) $range->to / 1e6,
        )->agent($now, self::EDGE_TRACES);
    }
}
