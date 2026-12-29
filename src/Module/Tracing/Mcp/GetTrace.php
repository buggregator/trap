<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\MaxLength;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Tracing\Config\Traces;
use Buggregator\Trap\Module\Tracing\Console\SpanBuffer;
use Buggregator\Trap\Module\Tracing\Console\TraceTree;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\View\TraceError;
use Buggregator\Trap\Server\Telemetry\Insight\Finding;
use Buggregator\Trap\Server\Telemetry\Insight\RepeatedQuery;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Server\Telemetry\View\SpanObject;
use Buggregator\Trap\Server\Telemetry\View\TraceCounts;
use Buggregator\Trap\Server\Telemetry\View\TraceEvents;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A stored trace of a Sentry SDK or an OTLP exporter, of all its projects or of one.
 *
 * - `format: text`: a header line, the findings of {@see TraceInsights} when there are any, then the tree of all its
 *   spans as the console prints OTLP spans, see {@see TraceSpans}.
 * - `format: spans`: the trace page of the web UI as an object: the root transaction, the counts, the spans as a
 *   flat list, the repeated queries, the related errors and the number of the log lines.
 *
 * @internal
 *
 * @psalm-import-type SpanJson from SpanObject
 */
final class GetTrace implements RenamedTool
{
    public const DEFAULT_MAX_SPANS = 300;
    public const MAX_SPANS = 2_000;

    public function __construct(
        private readonly TelemetryStore $store,
        private readonly TraceInsights $insights,
        private readonly TraceEvents $events,
        private readonly EventStore $eventStore,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'trace_get';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('get_trace', ['id' => 'trace_id'], takes: ['id', 'max_length']);
    }

    #[\Override]
    public function title(): string
    {
        return 'Get trace';
    }

    #[\Override]
    public function description(): string
    {
        return 'Reads one trace, of Sentry or OpenTelemetry. `format: text` (the default) gives plain text, as the '
            . 'Trap console prints OpenTelemetry traces: a header line with its spans, services, sources, projects, '
            . 'status and the time of its last change; the findings, when Trap found a problem, such as '
            . '`n_plus_one` for the same database query run 5 times or more in one transaction (the N+1 pattern), '
            . 'each with the span count, the total duration, the transaction, the place in the code when the spans '
            . 'tell it, the ID of the first span and the query with its values as `?`; then the tree of its spans '
            . 'and transactions with kind, duration, offset from the trace start, status, attributes, events and '
            . 'links. `format: spans` gives an object for code: `transaction`, the root transaction (null while '
            . 'none has arrived), with `parent_span_id`, `is_error` and `attributes` as a span has them; '
            . '`summary` with the counts and `status` of `traces_list`; `spans`, a flat list '
            . 'with `parent_span_id` to build the tree from, the earliest start first, `start_offset_ms` from the '
            . 'start of the root, each with `op`, `description`, `status`, `duration_ms`, `is_error`, `source`, '
            . '`service_name`, `peer_type` and `peer_address` (what it called), `attributes`, and '
            . '`is_transaction` for the entry span of another service; `n_plus_one`, the groups of repeated '
            . 'queries; `related_errors`, the Sentry errors of the trace with the `uuid` for `event_get`; '
            . '`related_log_count`, the log lines `logs_list` gives for the `trace_id`; `duration_ms` of the whole '
            . 'trace. Take the ID from `traces_list`, or from the `trace_id` of an event or a log line.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'trace_id' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'The ID of the trace, in any case: from `traces_list`, or the `trace_id` of an '
                        . 'event or a log line.',
                ],
                'project' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'Only the part of the trace sent to this project; leave it out for the whole trace.',
                ],
                'format' => [
                    'type' => 'string',
                    'enum' => ['text', 'spans'],
                    'default' => 'text',
                    'description' => '`text`: the trace as text to read. `spans`: its spans, errors and repeated '
                        . 'queries as an object.',
                ],
                'max_length' => MaxLength::schema(
                    description: '`format: text` only: the most characters of the text; a longer text is cut with '
                        . 'a notice.',
                ),
                'max_spans' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_SPANS,
                    'default' => self::DEFAULT_MAX_SPANS,
                    'description' => '`format: spans` only: the most spans to return, the earliest first; '
                        . '`spans_omitted` tells how many there were.',
                ],
            ],
            'required' => ['trace_id'],
            'additionalProperties' => false,
        ];
    }

    /**
     * None: `format: text` returns text, which MCP allows no `outputSchema` for.
     */
    #[\Override]
    public function outputSchema(): ?array
    {
        return null;
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    #[\Override]
    public function call(array $arguments): string|array
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        /** @var mixed $id */
        $id = $arguments['trace_id'] ?? null;
        \is_string($id) && $id !== '' or throw new \InvalidArgumentException('`trace_id` must be a non-empty string.');
        /** @var mixed $project */
        $project = $arguments['project'] ?? null;
        $project === null || \is_string($project) && $project !== '' or throw new \InvalidArgumentException(
            '`project` must be a non-empty string: leave it out for the whole trace.',
        );
        $spans = Arguments::choice($arguments, 'format', ['text', 'spans']) === 'spans';
        $other = $spans ? 'max_length' : 'max_spans';
        isset($arguments[$other]) and throw new \InvalidArgumentException(\sprintf(
            '`%s` is of `format: %s` only.',
            $other,
            $spans ? 'text' : 'spans',
        ));
        $projects = $project === null ? [] : [$project];
        $trace = $this->store->trace($id);
        $summary = $trace === null ? null : TraceSummary::of($trace, $projects);
        $summary === null and throw ToolError::notFound(\sprintf(
            'No trace with ID `%s`%s: it may have been dropped. Call `traces_list` for the current IDs.',
            $id,
            $project === null || $trace === null ? '' : " in project `$project`",
        ));
        $counts = $this->events->counts($summary->trace->id, $projects);

        return $spans
            ? $this->spans(
                $summary,
                $counts,
                $projects,
                \max(1, Arguments::integer($arguments, 'max_spans', 1, self::MAX_SPANS) ?? self::DEFAULT_MAX_SPANS),
            )
            : $this->text($summary, $counts, $projects, MaxLength::fromArguments($arguments));
    }

    /**
     * Above the tree, so a cut text keeps them: a line per finding, and the repeated query under it.
     *
     * @param list<Finding> $findings
     */
    private static function findings(Trace $trace, array $findings): string
    {
        if ($findings === []) {
            return '';
        }

        $text = "findings, the heaviest first:\n";
        foreach ($findings as $finding) {
            $name = $finding->transactionId === null ? '' : $trace->transactions[$finding->transactionId]->name ?? '';
            $text .= \sprintf(
                "- %s: %d spans, %.2f ms in total%s%s, first id:%s\n  %s\n",
                $finding->rule,
                $finding->count,
                $finding->totalMs,
                $name === '' ? '' : ", in transaction \"$name\"",
                $finding->origin === null ? '' : ", from {$finding->origin}",
                $finding->spanIds[0],
                $finding->summary,
            );
        }

        return $text;
    }

    /**
     * @param list<string> $names
     */
    private static function names(string $what, array $names): string
    {
        return match (\count($names)) {
            0 => '',
            1 => ", $what $names[0]",
            default => ", {$what}s " . \implode('/', $names),
        };
    }

    /**
     * Drops the blank lines around the tree and the trailing spaces of the header.
     */
    private static function clean(string $text): string
    {
        $text = (string) \preg_replace('/[ \t]+$/m', '', \str_replace("\r\n", "\n", $text));

        return \trim($text, "\n") . "\n";
    }

    /**
     * @param list<non-empty-string> $projects
     * @param int<0, max> $maxLength
     */
    private function text(TraceSummary $summary, TraceCounts $counts, array $projects, int $maxLength): string
    {
        $spans = TraceSpans::of($summary);
        $config = new Traces();
        $config->maxSpans = \max(1, \count($spans));
        $buffer = new SpanBuffer($config);
        $buffer->add(...$spans);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        (new TraceTree($buffer))->renderStored($output, $summary->trace->id);

        $text = \sprintf(
            "trace %s, %d %s%s%s%s, status %s, updated at %s\n%s%s",
            $summary->trace->id,
            $summary->spanCount(),
            $summary->spanCount() === 1 ? 'span' : 'spans',
            self::names('service', $summary->services),
            self::names('source', $summary->sources),
            self::names('project', $summary->projects),
            $summary->status($counts),
            Time::format($summary->trace->updatedAt),
            self::findings($summary->trace, $this->insights->of($summary->trace, $projects)),
            self::clean($output->fetch()),
        );

        return MaxLength::cut($text, $maxLength);
    }

    /**
     * @param list<non-empty-string> $projects
     * @param int<1, max> $maxSpans
     *
     * @return array<non-empty-string, mixed>
     */
    private function spans(TraceSummary $summary, TraceCounts $counts, array $projects, int $maxSpans): array
    {
        $root = $summary->rootTransaction();
        $base = $root?->start ?? $summary->start;
        $nodes = \array_values(\array_filter(
            $summary->nodes,
            static fn(Span|Transaction $node): bool => $node !== $root,
        ));
        // Stable: the spans of an unknown start keep the order of arrival, last
        \usort(
            $nodes,
            static fn(Span|Transaction $a, Span|Transaction $b): int => [$a->start === null, $a->start ?? 0.0]
                <=> [$b->start === null, $b->start ?? 0.0],
        );
        $count = \count($nodes);

        $result = [
            'trace_id' => $summary->trace->id,
            'duration_ms' => $summary->durationMs(),
            'transaction' => $root === null ? null : [
                'id' => $root->id,
                'transaction_name' => $root->name,
                'op' => $root->op === '' ? null : $root->op,
                'status' => $root->status,
                'is_error' => $root->isError(),
                'timestamp' => Time::output($root->start),
                'end_timestamp' => Time::output($root->end),
                'duration_ms' => TraceSummary::milliseconds($root->start, $root->end),
                'sources' => $summary->sources,
                'span_id' => SpanObject::spanId($root),
                'parent_span_id' => $root->parentSpanId,
                'source' => $root->source->value,
                'service_name' => $root->service === '' ? null : $root->service,
                'profile_uuid' => $this->profileOf($root->id),
                'attributes' => SpanObject::attributes($root),
            ],
            'summary' => [
                'status' => $summary->status($counts),
                'span_count' => $summary->spanCount(),
                'error_count' => $summary->errorCount($counts),
                'failed_spans' => $summary->failedSpans,
                'exceptions' => $counts->exceptions,
                'error_logs' => $counts->errorLogs,
            ],
            'spans' => \array_map(
                static fn(Span|Transaction $node): array => SpanObject::of($node, $base),
                \array_slice($nodes, 0, $maxSpans),
            ),
        ];
        $count > $maxSpans and $result['spans_omitted'] = ['reason' => 'too_many', 'count' => $count, 'limit' => $maxSpans];

        return $result + [
            'n_plus_one' => \array_values(\array_map(static fn(Finding $finding): array => [
                'transaction_id' => $finding->transactionId,
                'query' => $finding->summary,
                'count' => $finding->count,
                'total_ms' => $finding->totalMs,
                'origin' => $finding->origin,
                'span_ids' => $finding->spanIds,
            ], \array_filter(
                $this->insights->of($summary->trace, $projects),
                static fn(Finding $finding): bool => $finding->rule === RepeatedQuery::NAME,
            ))),
            'related_errors' => \array_map(static fn(TraceError $error): array => [
                'uuid' => $error->uuid,
                'span_id' => $error->spanId,
                'exception_type' => $error->type,
                'exception_value' => $error->value,
                'frame' => $error->frame,
                'timestamp' => Time::output($error->timestamp),
            ], $this->events->errors($summary->trace->id, $projects)),
            'related_log_count' => $counts->logs,
        ];
    }

    /**
     * The profiler event of the profile the Sentry SDK sent with the transaction, while the event is stored: the
     * profiler tags such an event with the transaction ID, as the trace page of the web UI finds it.
     *
     * @return non-empty-string|null The UUID of the latest such event.
     */
    private function profileOf(string $transactionId): ?string
    {
        // From the newest event
        foreach ($this->eventStore as $event) {
            if ($event->type === 'profiler'
                && \in_array($transactionId, $event->facets[Facets::TAG_PREFIX . 'sentry.transaction_id'] ?? [], true)
            ) {
                return $event->uuid;
            }
        }

        return null;
    }
}
