<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Sentry\Frontend\Api\ErrorEvent;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Json;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Charts;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Query as ChartQuery;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics\Request as MetricsRequest;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Sequence;
use Buggregator\Trap\Module\Sentry\Frontend\Api\ServiceMap;
use Buggregator\Trap\Module\Sentry\Frontend\Api\TraceSummary;
use Buggregator\Trap\Module\Sentry\Frontend\Api\TraceView;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\RegexpRoute;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Profile\ProfileReceivers;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\Feedback;
use Buggregator\Trap\Server\Telemetry\Insight\TraceInsights;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The `/api/sentry/*` and `/api/traces*` endpoints of the Sentry pages of the UI, as buggregator/server answers them.
 *
 * Exceptions are the `sentry` events of the feed; traces, logs, metrics and user feedback come from the
 * {@see TelemetryStore}.
 * Lists take `project` and the period: `window` (`1h`, `7d`, `all`) or `from` and `to`.
 *
 * @internal
 */
final class ApiController
{
    private const SOURCES = ['', 'sentry', 'otel'];
    private const KNOWN_MAX = 200;
    private const RELATED_LOGS_MAX = 200;

    public function __construct(
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
        private readonly TraceInsights $insights,
        private readonly Streams $streams,
    ) {}

    #[StaticRoute(Method::Get, 'api/sentry/counts')]
    #[AssertSuccess(Method::Get, 'api/sentry/counts?project=default&window=24h')]
    public function counts(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
    ): array {
        $scope = Scope::fromQuery($project, $window, $from, $to);

        // A trace with parts of both sources counts under each
        $traces = 0;
        $traceSources = $logSources = [Source::Sentry->value => 0, Source::Otel->value => 0];
        foreach ($this->telemetry->traces() as $trace) {
            foreach ($trace->transactions as $transaction) {
                if ($scope->contains($transaction->project, $transaction->start)) {
                    ++$traces;
                    foreach (self::sourcesOf($trace, $scope->project) as $source) {
                        ++$traceSources[$source];
                    }
                    break;
                }
            }
        }

        $logs = $this->scopedLogs($scope);
        foreach ($logs as $log) {
            ++$logSources[$log->source->value];
        }

        $exceptions = \count($this->scopedErrors($scope));
        return [
            'exceptions' => $exceptions,
            'traces' => $traces,
            'logs' => \count($logs),
            'metrics' => \count($this->scopedMetrics($scope)),
            'feedback' => \count($this->scopedFeedback($scope)),
            'by_source' => [
                // Exceptions come from Sentry SDKs only
                'exceptions' => [Source::Sentry->value => $exceptions, Source::Otel->value => 0],
                'traces' => $traceSources,
                'logs' => $logSources,
            ],
        ];
    }

    /**
     * User feedback, the newest first.
     *
     * @param string|null $eventId Only the feedback on the error of this Sentry event ID, with or without dashes.
     */
    #[StaticRoute(Method::Get, 'api/sentry/feedback')]
    #[AssertSuccess(Method::Get, 'api/sentry/feedback?event_id=5a9d&limit=50'),
        AssertFail(Method::Post, 'api/sentry/feedback'),]
    public function feedback(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam('event_id')] ?string $eventId = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 100,
    ): array {
        $eventId = Feedback::normalizeEventId((string) $eventId);
        $items = \array_values(\array_reverse(\array_filter(
            $this->scopedFeedback(Scope::fromQuery($project, $window, $from, $to)),
            static fn(Feedback $feedback): bool => $eventId === '' || $feedback->isAbout($eventId),
        )));

        $result = Json::page($items, Json::pageNumber($page), Json::limit($limit, 100));
        $result['data'] = \array_map(static fn(Feedback $feedback): array => [
            'id' => $feedback->id,
            'project' => $feedback->project,
            'event_id' => $feedback->eventId,
            'feedback_id' => $feedback->feedbackId,
            'name' => $feedback->name,
            'email' => $feedback->email,
            'message' => $feedback->message,
            'url' => $feedback->url,
            'source' => $feedback->source,
            'received_at' => Json::time($feedback->time),
            'payload' => $feedback->payload === [] ? null : $feedback->payload,
        ], $result['data']);

        return $result;
    }

    /**
     * @param string|null $grouped `true` for one row per fingerprint, most frequent first; newest events otherwise.
     * @param string|null $handled `true` or `false`; events without the mechanism flag match neither.
     */
    #[StaticRoute(Method::Get, 'api/sentry/exceptions')]
    #[AssertSuccess(Method::Get, 'api/sentry/exceptions?grouped=true&page=1')]
    public function exceptions(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $grouped = null,
        #[QueryParam] ?string $level = null,
        #[QueryParam] ?string $handled = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 50,
    ): array {
        $errors = \array_filter(
            $this->scopedErrors(Scope::fromQuery($project, $window, $from, $to)),
            static fn(ErrorEvent $error): bool => ($level === null || $level === '' || $error->level === $level)
                && ($handled === null || $handled === '' || $error->handled === ($handled === 'true')),
        );
        // Newest first
        \usort($errors, static fn(ErrorEvent $a, ErrorEvent $b): int => $b->time <=> $a->time);

        $page = Json::pageNumber($page);
        $limit = Json::limit($limit, 50);
        if ($grouped !== 'true') {
            $counts = [];
            foreach ($errors as $error) {
                $counts[$error->fingerprint] = ($counts[$error->fingerprint] ?? 0) + 1;
            }

            return Json::page(\array_map(static fn(ErrorEvent $error): array => [
                'id' => $error->uuid,
                'event_id' => $error->eventId,
                'fingerprint' => $error->fingerprint,
                'occurrence_count' => $counts[$error->fingerprint],
                'exception_type' => $error->type,
                'exception_value' => $error->value,
                'message' => self::message($error),
                'level' => $error->level,
                'handled' => $error->handled,
                'transaction' => $error->transaction,
                'received_at' => Json::time($error->time),
                'trace_id' => $error->traceId,
            ], $errors), $page, $limit);
        }

        /**
         * @var array<non-empty-string, array{
         *     fingerprint: string,
         *     exception_type: string,
         *     exception_value: string,
         *     message: non-empty-string|null,
         *     count: int<1, max>,
         *     first_seen: float,
         *     last_seen: float,
         *     level: string,
         *     handled: bool|null,
         *     sample_event_id: string
         * }> $groups
         */
        $groups = [];
        foreach ($errors as $error) {
            $group = $groups[$error->fingerprint] ?? null;
            if ($group === null) {
                // The newest event of the group is its sample.
                $groups[$error->fingerprint] = [
                    'fingerprint' => $error->fingerprint,
                    'exception_type' => $error->type,
                    'exception_value' => $error->value,
                    'message' => self::message($error),
                    'count' => 1,
                    'first_seen' => $error->time,
                    'last_seen' => $error->time,
                    'level' => $error->level,
                    'handled' => $error->handled,
                    'sample_event_id' => $error->uuid,
                ];
                continue;
            }

            ++$group['count'];
            $group['first_seen'] = $error->time;
            // Unhandled wins: one crash makes the group unhandled.
            $error->handled === null or $group['handled'] = $group['handled'] === null
                ? $error->handled
                : $group['handled'] && $error->handled;
            $groups[$error->fingerprint] = $group;
        }

        $groups = \array_values($groups);
        \usort($groups, static fn(array $a, array $b): int => [$b['count'], $b['last_seen']] <=> [$a['count'], $a['last_seen']]);

        return Json::page(\array_map(static function (array $group): array {
            $group['first_seen'] = Json::time($group['first_seen']);
            $group['last_seen'] = Json::time($group['last_seen']);
            return $group;
        }, $groups), $page, $limit);
    }

    /**
     * One row per trace, the newest first: its root transaction, the one without a parent span, else
     * the earliest. Traces of spans only, without any transaction, are not listed.
     * The counts and the `status` of a row are of the {@see TraceSummary}; `root_status` is the root's own.
     * `meta.cursor` is the cursor of the answer, for `since` of the next call.
     *
     * @param string|null $since A cursor of the HTTP API or a time: only the traces that changed after it. Unlike
     *        `from` and `to`, it compares the times Trap received them at, not the times of the senders.
     * @param string|null $source `sentry` or `otel`: traces with any part from it.
     * @param string|null $service Traces any part of which comes from the service.
     * @param string|null $name A part of the name of the root transaction, case-insensitive.
     * @param string|null $minDuration Milliseconds, a whole number: the root transaction took at least as long.
     * @param string|null $hasErrors `1` or `true`: only the traces with an error of {@see TraceSummary}.
     * @param string|null $sort `recent`, by default, or `duration`: the longest root transaction first.
     */
    #[StaticRoute(Method::Get, 'api/sentry/traces')]
    #[StaticRoute(Method::Get, 'api/traces')]
    #[AssertSuccess(Method::Get, 'api/sentry/traces?source=otel&page=2'),
        AssertSuccess(Method::Get, 'api/traces?name=orders&min_duration=100&has_errors=1&sort=duration'),]
    public function traces(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $service = null,
        #[QueryParam] ?string $name = null,
        #[QueryParam('min_duration')] ?string $minDuration = null,
        #[QueryParam('has_errors')] ?string $hasErrors = null,
        #[QueryParam] ?string $sort = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 50,
        #[QueryParam] ?string $since = null,
    ): array|Error {
        try {
            $after = $since === null ? null : $this->streams->since($since);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $byDuration = match ($sort ?? '') {
            '', 'recent' => false,
            'duration' => true,
            default => null,
        };
        if ($byDuration === null) {
            return new Error('sort must be recent or duration', 400);
        }

        $cursor = $this->streams->cursor()->encode();
        $selected = $this->selectTraces($project, $window, $from, $to, $source, $service, $name, $minDuration, $hasErrors, $after);
        if ($selected instanceof Error) {
            return $selected;
        }

        [$rows, $summary] = $selected;
        // A root without a duration or a start goes last
        $order = $byDuration
            ? static fn(Transaction $root): array => [$root->durationMs() ?? -\INF, $root->start ?? -\INF]
            : static fn(Transaction $root): array => [$root->start ?? -\INF];
        \usort($rows, static fn(array $a, array $b): int => $order($b[0]) <=> $order($a[0]));
        $result = Json::page($rows, Json::pageNumber($page), Json::limit($limit, 50));
        $result['data'] = \array_map(
            static fn(array $row): array => $row[1]->row($row[0], $row[3] ?? $summary($row[2])),
            $result['data'],
        );
        $result['meta']['cursor'] = $cursor;

        return $result;
    }

    /**
     * Waits for the traces of the filters of {@see self::traces()} that got a span or a transaction after `since`: the
     * newest `count` of them by that change, the oldest first, as rows of the list. Without `count` the answer is the
     * one row, with it `{"data": [...]}`. `timeout` is `15s` by default, `60s` at most; on it the answer is `408`. A
     * parameter it does not know, an empty one, one given twice, a period no bound reads or `window` with `from` or
     * `to` is `400`: read as absent, it would widen the wait.
     */
    #[StaticRoute(Method::Get, 'api/traces/wait')]
    #[AssertSuccess(Method::Get, 'api/traces/wait?name=orders&count=2'),
        AssertFail(Method::Post, 'api/traces/wait'),]
    public function tracesWait(?ServerRequestInterface $__request = null): array|Error
    {
        $params = EventQuery::params($__request?->getUri()->getQuery() ?? '');
        $one = static fn(string $name): ?string => ($params[$name] ?? [])[0] ?? null;
        try {
            LongPoll::check($params, [
                'project', 'window', 'from', 'to', 'source', 'service', 'name', 'min_duration', 'has_errors',
                'since', 'count', 'timeout',
            ]);
            LongPoll::once($params);
            Scope::check($one('window'), $one('from'), $one('to'));
            $after = $one('since') === null ? null : $this->streams->since((string) $one('since'));
            $timeout = LongPoll::timeout($one('timeout'));
            $count = LongPoll::count($one('count'));
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $select = fn(): array|Error => $this->selectTraces(
            $one('project'),
            $one('window'),
            $one('from'),
            $one('to'),
            $one('source'),
            $one('service'),
            $one('name'),
            $one('min_duration'),
            $one('has_errors'),
            $after,
        );
        $first = $select();
        if ($first instanceof Error) {
            return $first;
        }

        $rows = LongPoll::wait(
            // The error counts of a trace come from the events too
            function (): string {
                $cursor = $this->streams->cursor();

                return "{$cursor->traces}/{$cursor->events}";
            },
            static function (int $count) use ($select): array {
                $selected = $select();
                \assert(\is_array($selected));
                [$rows, $summary] = $selected;
                \usort($rows, static fn(array $a, array $b): int => $a[2]->spanSeq <=> $b[2]->spanSeq);

                // Only the rows of the answer are made: a row counts the errors of its trace
                return \array_map(
                    static fn(array $row): array => $row[1]->row($row[0], $summary($row[2])),
                    \array_slice($rows, -$count),
                );
            },
            $count ?? 1,
            $timeout,
            $__request,
        );

        if (\count($rows) < ($count ?? 1)) {
            return LongPoll::timedOut(\count($rows), $count ?? 1, $timeout, 'traces');
        }

        return $count === null ? $rows[0] : ['data' => $rows];
    }

    /**
     * Which of the traces have a transaction stored, so that a feed card links only to a trace that has a page:
     * SDKs put a trace ID on every error, with tracing off too.
     *
     * @param string|null $ids Comma-separated, at most 200.
     */
    #[StaticRoute(Method::Get, 'api/sentry/traces/known')]
    #[StaticRoute(Method::Get, 'api/traces/known')]
    #[AssertSuccess(Method::Get, 'api/traces/known?ids=a,b&project=shop', ['ids' => 'a,b', 'project' => 'shop'])]
    public function known(#[QueryParam] ?string $ids = null, #[QueryParam] ?string $project = null): array|Error
    {
        $ids = \array_values(\array_unique(\array_filter(
            \array_map('trim', \explode(',', (string) $ids)),
            static fn(string $id): bool => $id !== '',
        )));
        if (\count($ids) > self::KNOWN_MAX) {
            return new Error(\sprintf('at most %d ids', self::KNOWN_MAX), 400);
        }

        $project = self::project($project);
        $known = [];
        foreach ($ids as $id) {
            $this->telemetry->trace($id)?->root($project) === null or $known[] = $id;
        }

        return ['known' => $known];
    }

    /**
     * Answers 404 for a trace without a transaction: the UI probes traces of error events by ID.
     */
    #[RegexpRoute(Method::Get, '#^api/(?:sentry/)?traces/(?!(?:known|wait)$)(?<traceId>[\w-]++)$#')]
    #[AssertSuccess(Method::Get, 'api/sentry/traces/5b8efff798038103d269b633813fc60c', [
        'traceId' => '5b8efff798038103d269b633813fc60c',
        'project' => null,
    ]),
        AssertSuccess(Method::Get, 'api/traces/5b8efff798038103d269b633813fc60c', [
            'traceId' => '5b8efff798038103d269b633813fc60c',
            'project' => null,
        ]),
        AssertFail(Method::Get, 'api/sentry/traces/'),
        AssertFail(Method::Get, 'api/traces/wait'),]
    public function trace(string $traceId, #[QueryParam] ?string $project = null): array|Error
    {
        $project = self::project($project);
        $trace = $this->telemetry->trace($traceId);
        $root = $trace?->root($project);
        if ($trace === null || $root === null) {
            return Error::notFound('trace not found');
        }

        $findings = $this->insights->of($trace, $project === null ? [] : [$project]);
        $result = (new TraceView($trace, $project))->detail($root, $findings, $this->profileOf($root->id));

        $errors = $this->traceExceptions($traceId, $project);
        $logs = $this->traceLogs($traceId, $project);
        $errorLogs = \count(\array_filter($logs, static fn(LogLine $line): bool => LogLine::isError($line->level)));

        $result['summary'] = TraceSummary::of($trace, $project, \count($errors), $errorLogs)->json($root->status);
        $result['related_errors'] = \array_map(self::relatedError(...), $errors);
        // The tab it names lists `/api/sentry/logs`, which has no Monolog records
        $result['related_log_count'] = \count(\array_filter(
            $logs,
            static fn(LogLine $line): bool => $line->source !== LogLine::MONOLOG,
        ));

        return $result;
    }

    /**
     * The exceptions of a trace and its log lines of every source, the newest first: at most 200 lines,
     * `logs_total` counts them all.
     */
    #[RegexpRoute(Method::Get, '#^api/traces/(?<traceId>[\w-]++)/related$#')]
    #[AssertSuccess(Method::Get, 'api/traces/5b8efff798038103d269b633813fc60c/related?project=shop', [
        'traceId' => '5b8efff798038103d269b633813fc60c',
        'project' => 'shop',
    ])]
    public function related(string $traceId, #[QueryParam] ?string $project = null): array
    {
        $project = self::project($project);
        $logs = $this->traceLogs($traceId, $project);

        return [
            'trace_id' => $traceId,
            'exceptions' => \array_map(self::relatedError(...), $this->traceExceptions($traceId, $project)),
            'logs' => \array_map(
                static fn(LogLine $line): array => $line->json(),
                \array_slice($logs, 0, self::RELATED_LOGS_MAX),
            ),
            'logs_total' => \count($logs),
        ];
    }

    /**
     * @param string|null $level One level or several, comma-separated: `warn,warning`.
     * @param string|null $source `sentry` or `otel`.
     */
    #[StaticRoute(Method::Get, 'api/sentry/logs')]
    #[AssertSuccess(Method::Get, 'api/sentry/logs?level=warn,error&trace_id=abc&span_id=def')]
    public function logs(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $level = null,
        #[QueryParam('trace_id')] ?string $traceId = null,
        #[QueryParam('span_id')] ?string $spanId = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 100,
    ): array|Error {
        if (!\in_array($source ?? '', self::SOURCES, true)) {
            return new Error('source must be sentry or otel', 400);
        }

        $levels = \array_filter(\array_map('trim', \explode(',', (string) $level)), static fn(string $l): bool => $l !== '');
        $logs = \array_filter(
            $this->scopedLogs(Scope::fromQuery($project, $window, $from, $to)),
            static fn(Log $log): bool => ($levels === [] || \in_array($log->level, $levels, true))
                && ($traceId === null || $traceId === '' || \strcasecmp((string) $log->traceId, $traceId) === 0)
                && ($spanId === null || $spanId === '' || $log->spanId === $spanId)
                && ($source === null || $source === '' || $log->source->value === $source),
        );
        $logs = self::newestFirst($logs);

        $result = Json::page($logs, Json::pageNumber($page), Json::limit($limit, 100));
        $result['data'] = \array_map(fn(Log $log): array => [
            'id' => $log->id,
            'level' => $log->level,
            'severity_number' => $log->severityNumber,
            'body' => $log->body,
            'trace_id' => $log->traceId,
            'span_id' => $log->spanId,
            'log_ts' => Json::time($log->time),
            'attributes' => Json::map($log->attributes),
            'trace_exists' => $log->traceId !== null && $this->telemetry->trace($log->traceId) !== null,
            'source' => $log->source->value,
            'service_name' => $log->service,
        ], $result['data']);

        return $result;
    }

    /**
     * @param string|null $search A part of the name, case-insensitive.
     * @param string|null $type `counter`, `gauge` or `distribution`.
     * @param string|null $source `sentry` or `otel`.
     */
    #[StaticRoute(Method::Get, 'api/sentry/metrics')]
    #[AssertSuccess(Method::Get, 'api/sentry/metrics?type=counter&search=http&source=otel&unit=ms&service=shop')]
    public function metrics(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $name = null,
        #[QueryParam] ?string $search = null,
        #[QueryParam] ?string $type = null,
        #[QueryParam('trace_id')] ?string $traceId = null,
        #[QueryParam] ?string $unit = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $service = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 100,
    ): array|Error {
        if ($source !== null && !\in_array($source, ['', Source::Sentry->value, Source::Otel->value], true)) {
            return new Error('source must be sentry or otel', 400);
        }

        $metrics = \array_filter(
            $this->scopedMetrics(Scope::fromQuery($project, $window, $from, $to)),
            static fn(Metric $metric): bool => ($name === null || $name === '' || $metric->name === $name)
                && ($type === null || $type === '' || $metric->type === $type)
                && ($traceId === null || $traceId === '' || \strcasecmp((string) $metric->traceId, $traceId) === 0)
                && ($search === null || $search === '' || \stripos($metric->name, $search) !== false)
                && ($unit === null || $unit === '' || $metric->unit === $unit)
                && ($source === null || $source === '' || $metric->source->value === $source)
                && ($service === null || $service === '' || $metric->service === $service),
        );
        $metrics = self::newestFirst($metrics);

        $result = Json::page($metrics, Json::pageNumber($page), Json::limit($limit, 100));
        $result['data'] = \array_map(static fn(Metric $metric): array => [
            'id' => $metric->id,
            'name' => $metric->name,
            'type' => $metric->type,
            'value' => $metric->value,
            'unit' => $metric->unit,
            'trace_id' => $metric->traceId,
            'span_id' => $metric->spanId,
            'metric_ts' => Json::time($metric->time),
            'attributes' => Json::map($metric->attributes),
            'source' => $metric->source->value,
            'service_name' => $metric->service,
        ], $result['data']);

        return $result;
    }

    /**
     * The metrics of the period, the last 60 minutes by default: one entry per name, type, unit and source,
     * with what a chart of it can be split by. Filters: `name` (may repeat), `search`, `type`, `unit`, `source`,
     * `service`, `project`, `from`/`to` or `window`.
     */
    #[StaticRoute(Method::Get, 'api/sentry/metrics/names')]
    #[AssertSuccess(Method::Get, 'api/sentry/metrics/names?window=all&source=otel')]
    public function metricNames(?ServerRequestInterface $__request = null): array|Error
    {
        try {
            $request = MetricsRequest::fromQueryString((string) $__request?->getUri()->getQuery());
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        [$from, $to] = $request->period(\microtime(true));
        $upper = $to === null ? null : \floor($to) + 1.0;

        return ['data' => Charts::names(\array_filter(
            $this->telemetry->metrics(),
            static fn(Metric $metric): bool => $metric->time !== null
                && ($from === null || $metric->time >= \floor($from))
                && ($upper === null || $metric->time < $upper)
                && $request->matches($metric),
        ))];
    }

    /**
     * The chart lines of the named metrics, a metric without points left out. Takes the filters of
     * {@see self::metricNames()}, `attr.<key>=<value>`, `by` (an attribute or `service`), `step` (seconds),
     * `limit` (lines per metric, 1 to 50, 8 by default) and `buckets`.
     */
    #[StaticRoute(Method::Get, 'api/sentry/metrics/series')]
    #[AssertSuccess(Method::Get, 'api/sentry/metrics/series?name=http.requests&window=all&by=service&limit=3')]
    public function metricSeries(?ServerRequestInterface $__request = null): array|Error
    {
        try {
            $request = MetricsRequest::fromQueryString((string) $__request?->getUri()->getQuery());
            $attributes = $request->attributes();
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }
        if ($request->names === []) {
            return new Error('name is required', 400);
        }

        $step = $request->get('step');
        if ($step !== '' && (\preg_match('/^\d{1,9}$/', $step) !== 1 || (int) $step < 1 || (int) $step > 31_622_400)) {
            return new Error('step: seconds, a positive integer up to 31622400 (366 days)', 400);
        }
        $limit = $request->get('limit');
        if ($limit !== '' && (\preg_match('/^\d{1,2}$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 50)) {
            return new Error('limit: 1 to 50', 400);
        }
        $buckets = match ($request->get('buckets')) {
            '', '0', 'f', 'F', 'false', 'FALSE', 'False' => false,
            '1', 't', 'T', 'true', 'TRUE', 'True' => true,
            default => null,
        };
        if ($buckets === null) {
            return new Error('buckets must be true or false', 400);
        }

        $metrics = \array_values(\array_filter(
            $this->telemetry->metrics(),
            static fn(Metric $metric): bool => $metric->time !== null && $request->matches($metric),
        ));

        $now = \microtime(true);
        [$from, $to] = $request->period($now);
        if ($from === null || $to === null) {
            [$from, $to] = self::chartBounds($from, $to, $metrics, $now);
        } elseif ($from >= $to) {
            $to = $from + 60.0;
        }

        /** @var int<1, 50> $lines */
        $lines = $limit === '' ? 8 : (int) $limit;
        $query = new ChartQuery(
            from: $from,
            to: $to,
            step: $step === '' ? null : \max(1, (int) $step),
            by: $request->get('by'),
            limit: $lines,
            attributes: $attributes,
            buckets: $buckets,
        );

        return ['metrics' => Charts::series($metrics, $query)];
    }

    /**
     * The calls of a trace in time order; 404 for an unknown trace.
     */
    #[RegexpRoute(Method::Get, '#^api/sentry/traces/(?<traceId>[\w-]++)/sequence$#')]
    #[AssertSuccess(Method::Get, 'api/sentry/traces/5b8efff798038103d269b633813fc60c/sequence', [
        'traceId' => '5b8efff798038103d269b633813fc60c',
        'project' => null,
    ])]
    public function sequence(string $traceId, #[QueryParam] ?string $project = null): array|Error
    {
        $project = \trim((string) $project);
        $trace = $this->telemetry->trace($traceId);
        $result = $trace === null ? null : Sequence::json($trace, $project === '' ? null : $project);

        return $result ?? Error::notFound('trace not found');
    }

    /**
     * Services and the calls between them over a period: the last hour by default.
     *
     * @param string|null $window `15m`, `24h`, `all`, or a number of minutes.
     */
    #[StaticRoute(Method::Get, 'api/sentry/service-map')]
    #[AssertSuccess(Method::Get, 'api/sentry/service-map?project=default&window=1h')]
    public function serviceMap(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
    ): array {
        $now = \microtime(true);
        return ServiceMap::read($this->telemetry, self::project($project), $window, $from, $to, $now)->json($now);
    }

    /**
     * The traces through one edge of the service map, errors first, then the newest.
     *
     */
    #[StaticRoute(Method::Get, 'api/sentry/service-map/edge')]
    #[AssertSuccess(Method::Get, 'api/sentry/service-map/edge?source=a&target=b&limit=10&offset=20')]
    public function serviceMapEdge(
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $target = null,
        #[QueryParam('op_type')] ?string $opType = null,
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] int $limit = 50,
        #[QueryParam] int $offset = 0,
    ): array|Error {
        if ($source === null || $source === '' || $target === null || $target === '') {
            return new Error('source and target are required', 400);
        }

        $now = \microtime(true);
        $traces = ServiceMap::read($this->telemetry, self::project($project), $window, $from, $to, $now)
            ->edge($source, $target, $opType);

        return [
            'total' => \count($traces),
            'traces' => \array_slice($traces, \max(0, $offset), Json::limit($limit, 50)),
        ];
    }

    /**
     * @template T of Log|Metric
     * @param array<array-key, T> $items From the oldest received.
     * @return list<T> By their time, the newest first; the last received first among equal times.
     */
    private static function newestFirst(array $items): array
    {
        $items = \array_reverse(\array_values($items));
        // usort is stable: equal times keep the reversed order of arrival.
        \usort($items, static fn(Log|Metric $a, Log|Metric $b): int => ($b->time ?? 0) <=> ($a->time ?? 0));

        return $items;
    }

    private static function relatedError(ErrorEvent $error): array
    {
        return [
            'id' => $error->uuid,
            'span_id' => $error->spanId,
            'exception_type' => $error->type,
            'exception_value' => $error->value,
            'message' => self::message($error),
            'frame' => $error->frame(),
            'received_at' => Json::time($error->time),
            'event_ts' => Json::time($error->capturedTime()),
        ];
    }

    /**
     * The text of `captureMessage` or the log line sent with the exception; a title only without `exception_type`.
     *
     * @return non-empty-string|null
     */
    private static function message(ErrorEvent $error): ?string
    {
        return $error->message === '' ? null : $error->message;
    }

    /**
     * @return non-empty-string|null Null for any project.
     */
    private static function project(?string $project): ?string
    {
        $project = \trim((string) $project);
        return $project === '' ? null : $project;
    }

    /**
     * Where the data of the trace came from: `sentry`, `otel` or both.
     *
     * @param non-empty-string|null $project
     * @return list<'sentry'|'otel'>
     */
    private static function sourcesOf(Trace $trace, ?string $project): array
    {
        $sources = [];
        foreach ([$trace->transactions, $trace->spans] as $items) {
            foreach ($items as $item) {
                if ($project === null || $item->project === $project) {
                    $sources[$item->source->value] = $item->source->value;
                    if (\count($sources) === \count(Source::cases())) {
                        return \array_values($sources);
                    }
                }
            }
        }

        return \array_values($sources);
    }

    /**
     * The open ends of a chart's period from its points: the earliest, and the latest or now, whichever is later.
     * A container's clock may run ahead a little; a point from the far future does not stretch the chart.
     *
     * @param list<Metric> $metrics
     * @return array{float, float}
     */
    private static function chartBounds(?float $from, ?float $to, array $metrics, float $now): array
    {
        $times = \array_map(static fn(Metric $metric): float => (float) $metric->time, $metrics);
        $lowest = $times === [] ? null : \min($times);
        $highest = $times === [] ? null : \max($times);
        if ($to === null) {
            $to = $now;
            $highest !== null && $highest < $now + 300.0 and $to = \max($to, $highest);
        }
        if ($from === null) {
            $from = $lowest !== null && $lowest < $to ? $lowest : $to - 3600.0;
        }
        // A reversed or empty period is one minute from its start
        $from < $to or $to = $from + 60.0;

        return [$from, $to];
    }

    /**
     * The traces of the filters of the list, one row each, in no order. Traces of spans only, without any
     * transaction, are left out.
     *
     * @return array{list<array{Transaction, TraceView, Trace, TraceSummary|null}>, \Closure(Trace): TraceSummary}|Error
     *         The root transaction, the view, the trace and its summary when the filter counted it; and what counts
     *         the summary of a trace.
     */
    private function selectTraces(
        ?string $project,
        ?string $window,
        ?string $from,
        ?string $to,
        ?string $source,
        ?string $service,
        ?string $name,
        ?string $minDuration,
        ?string $hasErrors,
        ?Since $after,
    ): array|Error {
        if (!\in_array($source ?? '', self::SOURCES, true)) {
            return new Error('source must be sentry or otel', 400);
        }

        $minDuration ??= '';
        if ($minDuration !== '' && !\ctype_digit($minDuration)) {
            return new Error('min_duration must be milliseconds, a whole number', 400);
        }

        $errorsOnly = match ($hasErrors ?? '') {
            '', '0', 'false' => false,
            '1', 'true' => true,
            default => null,
        };
        if ($errorsOnly === null) {
            return new Error('has_errors must be 1 or 0', 400);
        }

        $scope = Scope::fromQuery($project, $window, $from, $to);
        $source ??= '';
        $service = \trim((string) $service);
        $name = \trim((string) $name);
        [$exceptions, $errorLogs] = $this->traceErrors($scope->project);
        $summary = static fn(Trace $trace): TraceSummary => TraceSummary::of(
            $trace,
            $scope->project,
            $exceptions[$trace->id] ?? 0,
            $errorLogs[$trace->id] ?? 0,
        );
        $minMs = $minDuration === '' ? null : \intval($minDuration);
        $rows = [];
        foreach ($this->telemetry->traces() as $trace) {
            if ($after?->takesTrace($trace) === false) {
                continue;
            }

            $root = $trace->root($scope->project);
            if ($root === null
                || !$scope->contains($root->project, $root->start)
                || ($name !== '' && \mb_stripos($root->name, $name) === false)
                || ($minMs !== null && ($root->durationMs() ?? -\INF) < $minMs)
            ) {
                continue;
            }

            $view = new TraceView($trace, $scope->project);
            // Only for a filter of them: they take every span
            if ($source !== '' || $service !== '') {
                [$sources, $services] = $view->sourcesAndServices();
                if ($source !== '' && !\in_array($source, $sources, true)
                    || $service !== '' && !\in_array($service, $services, true)
                ) {
                    continue;
                }
            }

            // Counted here only for the filter, and only when the cheaper counts have no error; the rows of the
            // answer are counted by the caller
            $counts = null;
            if ($errorsOnly && !isset($exceptions[$trace->id]) && !isset($errorLogs[$trace->id])) {
                $counts = $summary($trace);
                if ($counts->errorCount() === 0) {
                    continue;
                }
            }

            $rows[] = [$root, $view, $trace, $counts];
        }

        return [$rows, $summary];
    }

    /**
     * The exceptions and the error log lines of every trace, for the {@see TraceSummary} of a list.
     *
     * @param non-empty-string|null $project
     * @return array{array<array-key, int<1, max>>, array<array-key, int<1, max>>} Counts by trace ID, an int key
     *         for an all-digit one.
     */
    private function traceErrors(?string $project): array
    {
        $exceptions = $errorLogs = [];
        foreach ($this->scopedErrors(new Scope($project)) as $error) {
            // By the ID in lower case, as the telemetry store keeps the traces
            $id = $error->traceId === null ? null : \strtolower($error->traceId);
            $id === null or $exceptions[$id] = ($exceptions[$id] ?? 0) + 1;
        }

        // From the facets and fields, without a LogLine for every record
        foreach ($this->events as $event) {
            $trace = $event->facets[Facets::TRACE][0] ?? null;
            if ($trace !== null
                && $event->type === LogLine::MONOLOG
                && ($project === null || $event->projectKey() === $project)
                && LogLine::isError(LogLine::level($event->facets[Facets::LEVEL][0] ?? ''))
            ) {
                $trace = \strtolower($trace);
                $errorLogs[$trace] = ($errorLogs[$trace] ?? 0) + 1;
            }
        }

        foreach ($this->telemetry->logs() as $log) {
            if ($log->traceId !== null
                && ($project === null || $log->project === $project)
                && LogLine::isError(LogLine::level($log->level))
            ) {
                $trace = \strtolower($log->traceId);
                $errorLogs[$trace] = ($errorLogs[$trace] ?? 0) + 1;
            }
        }

        return [$exceptions, $errorLogs];
    }

    /**
     * @param non-empty-string|null $project
     * @return list<ErrorEvent> The newest first.
     */
    private function traceExceptions(string $traceId, ?string $project): array
    {
        $errors = \array_values(\array_filter(
            $this->scopedErrors(new Scope($project)),
            static fn(ErrorEvent $error): bool => \strcasecmp((string) $error->traceId, $traceId) === 0,
        ));
        \usort($errors, static fn(ErrorEvent $a, ErrorEvent $b): int => $b->time <=> $a->time);

        return $errors;
    }

    /**
     * @param non-empty-string|null $project
     * @return list<LogLine> The newest first.
     */
    private function traceLogs(string $traceId, ?string $project): array
    {
        $lines = [];
        // The store iterates from the newest event
        foreach ($this->events as $event) {
            if (\strcasecmp($event->facets[Facets::TRACE][0] ?? '', $traceId) === 0
                && ($project === null || $event->projectKey() === $project)
            ) {
                $line = LogLine::fromEvent($event);
                $line === null or $lines[] = $line;
            }
        }

        $lines = \array_reverse($lines);
        foreach ($this->telemetry->logs() as $log) {
            \strcasecmp((string) $log->traceId, $traceId) === 0 && ($project === null || $log->project === $project)
                and $lines[] = LogLine::fromLog($log);
        }

        // usort is stable: lines of equal times keep the order of arrival within a source, reversed
        $lines = \array_reverse($lines);
        \usort($lines, static fn(LogLine $a, LogLine $b): int => ($b->time ?? 0) <=> ($a->time ?? 0));

        return $lines;
    }

    /**
     * The profiler event of the profile the Sentry SDK sent with the transaction, while the event is stored.
     * The profiler tags such an event with the transaction ID, as {@see ProfileReceivers::SENTRY} profiles get.
     *
     * @return non-empty-string|null The UUID of the latest such event.
     */
    private function profileOf(string $transactionId): ?string
    {
        // From the newest event
        foreach ($this->events as $event) {
            if ($event->type === 'profiler'
                && \in_array($transactionId, $event->facets[Facets::TAG_PREFIX . 'sentry.transaction_id'] ?? [], true)
            ) {
                return $event->uuid;
            }
        }

        return null;
    }

    /**
     * @return list<ErrorEvent>
     */
    private function scopedErrors(Scope $scope): array
    {
        $result = [];
        foreach ($this->events as $event) {
            $error = ErrorEvent::fromEvent($event);
            $error !== null && $scope->contains($error->project, $error->time) and $result[] = $error;
        }

        return $result;
    }

    /**
     * @return list<Log>
     */
    private function scopedLogs(Scope $scope): array
    {
        return \array_values(\array_filter(
            $this->telemetry->logs(),
            static fn(Log $log): bool => $scope->contains($log->project, $log->time),
        ));
    }

    /**
     * @return list<Feedback> From the oldest.
     */
    private function scopedFeedback(Scope $scope): array
    {
        return \array_values(\array_filter(
            $this->telemetry->feedback(),
            static fn(Feedback $feedback): bool => $scope->contains($feedback->project, $feedback->time),
        ));
    }

    /**
     * @return list<Metric>
     */
    private function scopedMetrics(Scope $scope): array
    {
        return \array_values(\array_filter(
            $this->telemetry->metrics(),
            static fn(Metric $metric): bool => $scope->contains($metric->project, $metric->time),
        ));
    }
}
