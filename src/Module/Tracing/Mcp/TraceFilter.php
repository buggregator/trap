<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\TextSearch;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Mcp\Tool\TimeRange;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Support\Json;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;
use Buggregator\Trap\Support\Match\Wildcard;

/**
 * Which traces `traces_list` and `traces_wait` take: the trace filter of the MCP contract. The cheap conditions
 * are checked first, the spans and the search last.
 *
 * @internal
 */
final class TraceFilter
{
    public const SOURCES = ['sentry', 'otel'];

    /** The arguments of the filter, in the order of the input schema. */
    public const ARGUMENTS = [
        'trace_id', 'project', 'source', 'has_errors', 'n_plus_one', 'service', 'name', 'min_duration_ms', 'spans',
        'min_spans', 'has_root', 'from', 'to', 'search', 'regex',
    ];

    /**
     * @param list<non-empty-string> $projects The parts of a trace sent to these projects are listed;
     *        every part when empty.
     * @param list<non-empty-string> $traceIds In lower case; any trace when empty.
     * @param list<Wildcard> $services Any service when empty.
     * @param list<SpanCondition> $spans
     * @param bool $failedOnly Only the traces with a failed span or transaction: `errors_only` of `list_traces`.
     */
    private function __construct(
        public readonly array $projects,
        private readonly array $traceIds,
        private readonly ?string $source,
        private readonly bool $hasErrors,
        private readonly bool $nPlusOne,
        private readonly TimeRange $time,
        private readonly array $services,
        private readonly ?Wildcard $name,
        private readonly ?float $minDuration,
        private readonly array $spans,
        private readonly ?int $minSpans,
        private readonly ?bool $hasRoot,
        private readonly ?TextMatch $search,
        private readonly bool $failedOnly,
    ) {}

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
                'enum' => self::SOURCES,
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
            'spans' => SpanCondition::schema(),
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
    public static function fromArguments(array $arguments, float $now): self
    {
        $time = Time::range($arguments, $now);
        /** @var mixed $name */
        $name = $arguments['name'] ?? null;
        $name === null || \is_string($name) && $name !== ''
            or throw new \InvalidArgumentException('`name` must be a non-empty string.');
        $source = isset($arguments['source']) ? Arguments::choice($arguments, 'source', self::SOURCES) : null;
        /** @var mixed $hasRoot */
        $hasRoot = $arguments['has_root'] ?? null;
        $hasRoot === null || \is_bool($hasRoot) or throw new \InvalidArgumentException('`has_root` must be a boolean.');
        /** @var list<non-empty-string> $projects */
        $projects = Arguments::strings($arguments, 'project', nonEmpty: true);
        /** @var list<non-empty-string> $traceIds */
        $traceIds = \array_map(\strtolower(...), Arguments::strings($arguments, 'trace_id', nonEmpty: true));

        return new self(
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
     * Whether the trace ID is taken, before a summary of the trace is made.
     */
    public function takesId(string $traceId): bool
    {
        return $this->traceIds === [] || \in_array(\strtolower($traceId), $this->traceIds, true);
    }

    /**
     * @param \Closure(): int $nPlusOne The groups of repeated queries of the trace, asked only when needed.
     *
     * @throws PatternFailed When the regular expression of the search fails on the trace.
     */
    public function matches(TraceSummary $trace, TraceCounts $counts, \Closure $nPlusOne): bool
    {
        return $this->takesId($trace->trace->id)
            && (!$this->hasErrors || $trace->failedSpans + $counts->exceptions + $counts->errorLogs > 0)
            && (!$this->failedOnly || $trace->failedSpans > 0)
            && ($this->source === null || \in_array($this->source, $trace->sources, true))
            && $this->time->contains($trace->trace->updatedAt)
            && ($this->hasRoot === null || ($trace->rootTransaction() !== null) === $this->hasRoot)
            && ($this->minSpans === null || $trace->spanCount() >= $this->minSpans)
            && ($this->services === [] || $this->matchesService($trace->services))
            && ($this->name === null || $this->name->matches($trace->name() ?? ''))
            && ($this->minDuration === null || ($trace->durationMs() ?? -1.0) >= $this->minDuration)
            && (!$this->nPlusOne || $nPlusOne() > 0)
            && $this->matchesSpans($trace)
            && ($this->search === null || $this->search->matches(self::text($trace)));
    }

    /**
     * A line each: the name of a span, its status message, the name of a span event such as `exception`,
     * and an attribute of a span, a span event or a resource as `key=value`.
     */
    private static function text(TraceSummary $trace): string
    {
        $lines = [];
        foreach (TraceSpans::of($trace) as $span) {
            $lines[] = $span->name;
            $span->status->message === '' or $lines[] = $span->status->message;
            self::attributes($span->attributes, $lines);
            foreach ($span->events as $event) {
                $lines[] = $event->name;
                self::attributes($event->attributes, $lines);
            }
        }

        foreach (TraceSpans::resources($trace) as $attributes) {
            self::attributes($attributes, $lines);
        }

        return \implode("\n", $lines);
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @param list<string> $lines
     */
    private static function attributes(array $attributes, array &$lines): void
    {
        /** @var mixed $value */
        foreach ($attributes as $key => $value) {
            $lines[] = $key . '=' . (\is_scalar($value) ? (string) $value : self::json($value));
        }
    }

    private static function json(mixed $value): string
    {
        try {
            return Json::encode($value);
        } catch (\JsonException) {
            return '';
        }
    }

    /**
     * Each condition is met by a node of the trace, the root transaction included.
     */
    private function matchesSpans(TraceSummary $trace): bool
    {
        if ($this->spans === []) {
            return true;
        }

        $spans = \array_map(static fn($node): array => SpanObject::of($node, null), $trace->nodes);
        foreach ($this->spans as $condition) {
            $met = false;
            foreach ($spans as $span) {
                if ($condition->matches($span)) {
                    $met = true;
                    break;
                }
            }

            if (!$met) {
                return false;
            }
        }

        return true;
    }

    /**
     * A trace without services matches as one of an empty name, so `*` takes every trace.
     *
     * @param list<non-empty-string> $services
     */
    private function matchesService(array $services): bool
    {
        foreach ($this->services as $pattern) {
            foreach ($services === [] ? [''] : $services as $service) {
                if ($pattern->matches($service)) {
                    return true;
                }
            }
        }

        return false;
    }
}
