<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Mcp;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\MaxLength;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Tracing\TraceRead;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * A stored trace of a Sentry SDK or an OTLP exporter, of all its projects or of one, as {@see TraceRead} gives it:
 * `format: text` its text, `format: spans` its object. The HTTP API gives them too.
 *
 * @internal
 */
final class GetTrace implements RenamedTool
{
    public const DEFAULT_MAX_SPANS = TraceRead::DEFAULT_MAX_SPANS;
    public const MAX_SPANS = TraceRead::MAX_SPANS;

    public function __construct(
        private readonly TraceRead $read,
        private readonly TelemetryStore $store,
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
        $summary = $this->read->summary($id, $projects);
        $summary === null and throw ToolError::notFound(\sprintf(
            'No trace with ID `%s`%s: it may have been dropped. Call `traces_list` for the current IDs.',
            $id,
            $project === null || $this->store->trace($id) === null ? '' : " in project `$project`",
        ));

        return $spans
            ? $this->read->spans(
                $summary,
                $projects,
                \max(1, Arguments::integer($arguments, 'max_spans', 1, self::MAX_SPANS) ?? self::DEFAULT_MAX_SPANS),
            )
            : $this->read->text($summary, $projects, MaxLength::fromArguments($arguments));
    }
}
