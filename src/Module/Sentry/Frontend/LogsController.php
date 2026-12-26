<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Json;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogStream;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Stream\Streams;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The one {@see LogStream} of the Logs page, as buggregator/server answers it, with one level vocabulary,
 * {@see LogLine::LEVELS}.
 *
 * Every endpoint takes the filters of {@see LogFilter::fromQuery()}: `source` and `level` as comma lists, `channel`,
 * `service`, `trace_id`, `span_id`, `search`, `project`, and the period: `window` (`1h`, `7d`, `all`) or `from`
 * and `to`. An unknown source or level is `400`.
 *
 * @internal
 */
final class LogsController
{
    /** A wider histogram gets wider buckets. */
    private const MAX_BUCKETS = 1440;

    private const MAX_BUCKET = 366 * 24 * 3600;

    /** The widest bucket a widened histogram gets, 100 years: wider ones would overflow the bucket arithmetic. */
    private const MAX_SPAN = 100 * 366 * 24 * 3600;

    /** The start of the year 10000: a later time, or one before 1970, has no bar. */
    private const MAX_TIME = 253_402_300_800.0;

    public function __construct(
        private readonly LogStream $stream,
        private readonly Streams $streams,
    ) {}

    /**
     * A page of log lines, the newest first. `meta.cursor` is the cursor of the answer, for `since` of the next call.
     *
     * @param string|null $since A cursor of the HTTP API or a time: only the lines that came after it. Unlike
     *        `from` and `to`, it compares the times Trap received them at, not the times of the senders.
     */
    #[StaticRoute(Method::Get, 'api/logs')]
    #[AssertSuccess(Method::Get, 'api/logs?source=monolog,otel&level=warn,error&search=%22disk+full%22&limit=50&page=2'),
        AssertFail(Method::Post, 'api/logs'),]
    public function logs(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $level = null,
        #[QueryParam] ?string $channel = null,
        #[QueryParam] ?string $service = null,
        #[QueryParam('trace_id')] ?string $traceId = null,
        #[QueryParam('span_id')] ?string $spanId = null,
        #[QueryParam] ?string $search = null,
        #[QueryParam] int $page = 1,
        #[QueryParam] int $limit = 100,
        #[QueryParam] ?string $since = null,
    ): array|Error {
        $filter = LogFilter::fromQuery($project, $window, $from, $to, $source, $level, $channel, $service, $traceId, $spanId, $search);
        if (\is_string($filter)) {
            return new Error($filter, 400);
        }

        try {
            $after = $since === null ? null : $this->streams->since($since);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $cursor = $this->streams->cursor()->encode();
        $lines = $this->stream->lines($filter, after: $after);
        $result = Json::page($lines, Json::pageNumber($page), Json::limit($limit, 100));
        $result['data'] = \array_map(static fn(LogLine $line): array => $line->json(), $result['data']);
        $result['meta']['cursor'] = $cursor;

        return $result;
    }

    /**
     * Waits for the log lines of the filters of {@see self::logs()} after `since`: the newest `count` of them by time,
     * the oldest first, as lines of the list. Without `count` the answer is the one line, with it `{"data": [...]}`.
     * `timeout` is `15s` by default, `60s` at most; on it the answer is `408`. A parameter it does not know, an empty
     * one, one given twice, a period no bound reads, `window` with `from` or `to` or a filter of no value is `400`:
     * read as absent, it would widen the wait.
     */
    #[StaticRoute(Method::Get, 'api/logs/wait')]
    #[AssertSuccess(Method::Get, 'api/logs/wait?level=error&count=2'),
        AssertFail(Method::Post, 'api/logs/wait'),]
    public function logsWait(?ServerRequestInterface $__request = null): array|Error
    {
        $params = EventQuery::params($__request?->getUri()->getQuery() ?? '');
        $one = static fn(string $name): ?string => ($params[$name] ?? [])[0] ?? null;
        try {
            LongPoll::check($params, [
                'project', 'window', 'from', 'to', 'source', 'level', 'channel', 'service', 'trace_id', 'span_id',
                'search', 'since', 'count', 'timeout',
            ]);
            LongPoll::once($params);
            Scope::check($one('window'), $one('from'), $one('to'));
            $after = $one('since') === null ? null : $this->streams->since((string) $one('since'));
            $timeout = LongPoll::timeout($one('timeout'));
            $count = LongPoll::count($one('count'));
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        // Made again for each look: the window slides with the clock
        $filter = static fn(): LogFilter|string => LogFilter::fromQuery(
            $one('project'),
            $one('window'),
            $one('from'),
            $one('to'),
            $one('source'),
            $one('level'),
            $one('channel'),
            $one('service'),
            $one('trace_id'),
            $one('span_id'),
            $one('search'),
        );
        $first = $filter();
        if (\is_string($first)) {
            return new Error($first, 400);
        }

        // A list of commas or a search of no word filters nothing
        foreach (['source' => $first->sources, 'level' => $first->levels, 'search' => $first->terms] as $name => $parsed) {
            if ($one($name) !== null && $parsed === []) {
                return new Error("{$name}: no value in it", 400);
            }
        }

        $lines = LongPoll::wait(
            fn(): string => (string) $this->streams->cursor()->logs,
            function (int $count) use ($filter, $after): array {
                $current = $filter();
                \assert(!\is_string($current));

                // The newest first
                return \array_reverse(\array_map(
                    static fn(LogLine $line): array => $line->json(),
                    \array_slice($this->stream->lines($current, after: $after), 0, $count),
                ));
            },
            $count ?? 1,
            $timeout,
            $__request,
        );

        if (\count($lines) < ($count ?? 1)) {
            return LongPoll::timedOut(\count($lines), $count ?? 1, $timeout, 'log lines');
        }

        return $count === null ? $lines[0] : ['data' => $lines];
    }

    /**
     * The values of the facets `source`, `level`, `channel` and `service` with their counts of lines.
     * The counts of a facet leave out its own filter, so that a picked level still lists the others;
     * `source` and `level` list every value of their vocabulary, zero included.
     */
    #[StaticRoute(Method::Get, 'api/logs/facets')]
    #[AssertSuccess(Method::Get, 'api/logs/facets?level=error&window=1h')]
    public function facets(
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $level = null,
        #[QueryParam] ?string $channel = null,
        #[QueryParam] ?string $service = null,
        #[QueryParam('trace_id')] ?string $traceId = null,
        #[QueryParam('span_id')] ?string $spanId = null,
        #[QueryParam] ?string $search = null,
    ): array|Error {
        $filter = LogFilter::fromQuery($project, $window, $from, $to, $source, $level, $channel, $service, $traceId, $spanId, $search);
        if (\is_string($filter)) {
            return new Error($filter, 400);
        }

        $facets = [
            LogFilter::FACET_SOURCE => \array_fill_keys(LogFilter::SOURCES, 0),
            LogFilter::FACET_LEVEL => \array_fill_keys(LogLine::LEVELS, 0),
            LogFilter::FACET_CHANNEL => [],
            LogFilter::FACET_SERVICE => [],
        ];
        foreach ($facets as $facet => $counts) {
            foreach ($this->stream->lines($filter, $facet) as $line) {
                $value = match ($facet) {
                    LogFilter::FACET_SOURCE => $line->source,
                    LogFilter::FACET_LEVEL => $line->level,
                    LogFilter::FACET_CHANNEL => $line->channel,
                    LogFilter::FACET_SERVICE => $line->service,
                };
                $value === null || $value === '' or $counts[$value] = ($counts[$value] ?? 0) + 1;
            }

            // An object even when empty or when the values are digits
            $facets[$facet] = (object) $counts;
        }

        return $facets;
    }

    /**
     * Log lines per time bucket, the oldest first: `{bucket, data: [{t, total, error}]}`, where `t` is the start
     * of the bucket in Unix seconds and `error` counts the `error` and `fatal` lines. Empty buckets are left out.
     *
     * @param int|string $bucket Bucket width in seconds; wider when the lines span more than 1440 of them.
     */
    #[StaticRoute(Method::Get, 'api/logs/histogram')]
    #[AssertSuccess(Method::Get, 'api/logs/histogram?bucket=60&source=sentry'),
        AssertFail(Method::Post, 'api/logs/histogram'),]
    public function histogram(
        #[QueryParam] int|string $bucket = 60,
        #[QueryParam] ?string $project = null,
        #[QueryParam] ?string $window = null,
        #[QueryParam] ?string $from = null,
        #[QueryParam] ?string $to = null,
        #[QueryParam] ?string $source = null,
        #[QueryParam] ?string $level = null,
        #[QueryParam] ?string $channel = null,
        #[QueryParam] ?string $service = null,
        #[QueryParam('trace_id')] ?string $traceId = null,
        #[QueryParam('span_id')] ?string $spanId = null,
        #[QueryParam] ?string $search = null,
    ): array|Error {
        if ((\is_string($bucket) && \preg_match('/^\d{1,9}$/', $bucket) !== 1)
            || (int) $bucket < 1
            || (int) $bucket > self::MAX_BUCKET
        ) {
            return new Error(\sprintf('bucket: seconds, a positive integer up to %d (366 days)', self::MAX_BUCKET), 400);
        }

        $filter = LogFilter::fromQuery($project, $window, $from, $to, $source, $level, $channel, $service, $traceId, $spanId, $search);
        if (\is_string($filter)) {
            return new Error($filter, 400);
        }

        $bucket = (int) $bucket;
        $lines = \array_filter(
            $this->stream->lines($filter),
            static fn(LogLine $line): bool => $line->time !== null && $line->time >= 0 && $line->time < self::MAX_TIME,
        );
        if ($lines !== []) {
            $times = \array_map(static fn(LogLine $line): float => (float) $line->time, $lines);
            $span = \max($times) - \min($times);
            $width = (float) ($bucket * self::MAX_BUCKETS);
            $span > $width and $bucket = (int) \min(\ceil($span / $width) * (float) $bucket, (float) self::MAX_SPAN);
        }

        /** @var array<int, array{t: int, total: int<1, max>, error: int<0, max>}> $buckets */
        $buckets = [];
        foreach ($lines as $line) {
            $t = (int) \floor((float) $line->time / (float) $bucket) * $bucket;
            $buckets[$t] ??= ['t' => $t, 'total' => 0, 'error' => 0];
            ++$buckets[$t]['total'];
            LogLine::isError($line->level) and ++$buckets[$t]['error'];
        }
        \ksort($buckets);

        return ['bucket' => $bucket, 'data' => \array_values($buckets)];
    }
}
