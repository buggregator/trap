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
use Buggregator\Trap\Server\Stream\Cursor;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The one {@see LogStream} of the Logs page, as buggregator/server answers it, with one level vocabulary,
 * {@see LogLine::LEVELS}.
 *
 * Every endpoint takes the filters of {@see LogFilter::fromQuery()}: `source` and `level` as comma lists, `channel`,
 * `service`, `trace_id`, `span_id`, `search`, `project`, and the period: `window` (`1h`, `7d`, `all`) or `from`
 * and `to`. An unknown source or level is `400`.
 *
 * The list and the wait also take Trap's own `project` repeated, for the lines of any of the projects, and `match`,
 * a PCRE pattern without delimiters over the texts `search` reads, matched in any case; with `search`, repeated,
 * empty or not compiling it is `400`, and so is a pattern that hits a PCRE limit. Each line they answer has Trap's
 * own `time`, Unix seconds as a float, next to `timestamp`: see {@see LogLine::unixTime()}.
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
     * A page of log lines, the newest first. `meta.cursor` is the cursor of the answer, for `since` of the next call;
     * Trap's own `meta.has_more` tells that pages follow.
     *
     * Trap's own `order=oldest` lists the lines added or changed after `since` in the order of the log journal, as a
     * reader by cursor takes them, up to `limit` and without `page`: when the limit leaves out more, `meta.has_more`,
     * `meta.cursor` goes on right after the last line listed.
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
        ?ServerRequestInterface $__request = null,
    ): array|Error {
        $filter = LogFilter::fromQuery($project, $window, $from, $to, $source, $level, $channel, $service, $traceId, $spanId, $search);
        if (\is_string($filter)) {
            return new Error($filter, 400);
        }

        $params = EventQuery::params($__request?->getUri()->getQuery() ?? '');
        try {
            $oldest = self::oldest($params);
            $filter = self::own($params, $search)($filter);
            $after = $since === null ? null : $this->streams->since($since);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        $cursor = $this->streams->cursor();
        $limit = Json::limit($limit, 100);
        try {
            if ($oldest) {
                return $this->oldestPage($filter, $after, $limit, $cursor);
            }

            $lines = $this->stream->lines($filter, after: $after);
        } catch (PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

        $page = Json::pageNumber($page);
        $result = Json::page($lines, $page, $limit);
        $result['data'] = \array_map(static fn(LogLine $line): array => $line->jsonWithTime(), $result['data']);
        $result['meta']['cursor'] = $cursor->encode();
        $result['meta']['has_more'] = $page * $limit < $result['meta']['total'];

        return $result;
    }

    /**
     * Waits for the log lines of the filters of {@see self::logs()} after `since`: the newest `count` of them by time,
     * the oldest first, as lines of the list. Without `count` the answer is the one line, with it `{"data": [...]}`.
     * `timeout` is `15s` by default, `60s` at most; on it the answer is `408`. A parameter it does not know, an empty
     * one, one given twice but `project`, a period no bound reads, `window` with `from` or `to` or a filter of no value
     * is `400`: read as absent, it would widen the wait.
     *
     * Trap's own `order=oldest` waits for the first `count` lines added or changed after `since`, in the order of the
     * log journal, as a reader by cursor takes them, and always answers `{"data": [...], "meta": {"cursor",
     * "has_more"}}`: the cursor goes on right after the last line of `data` when more matching lines are left,
     * `has_more`. The `408` of such a wait carries the lines that came, with `data` and `meta` too.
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
                'search', 'match', 'since', 'count', 'timeout', 'order',
            ]);
            $once = $params;
            // Any of its values
            unset($once['project']);
            LongPoll::once($once);
            $oldest = self::oldest($params);
            $own = self::own($params, $one('search'));
            Scope::check($one('window'), $one('from'), $one('to'));
            $after = $one('since') === null ? null : $this->streams->since((string) $one('since'));
            $timeout = LongPoll::timeout($one('timeout'));
            $count = LongPoll::count($one('count'));
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        // Made again for each look: the window slides with the clock
        $filter = static function () use ($one, $own): LogFilter|string {
            $filter = LogFilter::fromQuery(
                null,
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

            return \is_string($filter) ? $filter : $own($filter);
        };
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

        if ($oldest) {
            return $this->waitOldest($filter, $after, $count ?? 1, $timeout, $__request);
        }

        try {
            $lines = LongPoll::wait(
                fn(): string => (string) $this->streams->cursor()->logs,
                function (int $count) use ($filter, $after): array {
                    $current = $filter();
                    \assert(!\is_string($current));

                    // The newest first
                    return \array_reverse(\array_map(
                        static fn(LogLine $line): array => $line->jsonWithTime(),
                        \array_slice($this->stream->lines($current, after: $after), 0, $count),
                    ));
                },
                $count ?? 1,
                $timeout,
                $__request,
            );
        } catch (PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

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

    /**
     * Reads Trap's own `order`: `newest`, as buggregator/server lists, or `oldest`.
     *
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     *
     * @throws \InvalidArgumentException For another order, one given twice, or `oldest` with a page or an offset, which
     *         the cursor takes the place of.
     */
    private static function oldest(array $params): bool
    {
        $order = $params['order'] ?? ['newest'];
        $order === ['newest'] || $order === ['oldest'] or throw new \InvalidArgumentException('order: newest or oldest');
        $order === ['oldest'] && (isset($params['page']) || isset($params['offset']))
            and throw new \InvalidArgumentException('order=oldest goes on by `since` with `meta.cursor`, not by page');

        return $order === ['oldest'];
    }

    /**
     * Reads Trap's own conditions of a filter: the repeated `project`, any of whose values a line is of, and `match`.
     *
     * @param array<non-empty-string, list<string>> $params Of {@see EventQuery::params()}.
     * @param string|null $search The `search` of the query, which `match` takes the place of.
     *
     * @return \Closure(LogFilter): LogFilter Adds them to a filter.
     *
     * @throws \InvalidArgumentException For a `match` given twice, empty, with a `search` or one that does not compile.
     */
    private static function own(array $params, ?string $search): \Closure
    {
        $projects = [];
        foreach ($params['project'] ?? [] as $project) {
            $project = \trim($project);
            $project === '' or $projects[] = $project;
        }

        $values = $params['match'] ?? [];
        $match = null;
        if ($values !== []) {
            \count($values) === 1 or throw new \InvalidArgumentException('match: given more than once');
            LongPoll::blank($values[0]) and throw new \InvalidArgumentException('match: empty, leave it out instead');
            $search === null || \trim($search) === ''
                or throw new \InvalidArgumentException('search, match: give one of them');
            $match = TextMatch::regex($values[0], 'match');
        }

        return static function (LogFilter $filter) use ($projects, $match): LogFilter {
            $filter = $filter->inProjects($projects);

            return $match === null ? $filter : $filter->matching($match);
        };
    }

    /**
     * The page of `order=oldest`.
     *
     * @param int<1, 500> $limit
     * @param Cursor $now The cursor of the answer when nothing is left out.
     *
     * @throws PatternFailed
     */
    private function oldestPage(LogFilter $filter, ?Since $after, int $limit, Cursor $now): array
    {
        $lines = $this->stream->oldest($filter, $after);
        $listed = \array_slice($lines, 0, $limit);
        $hasMore = \count($lines) > $limit;
        $last = \end($listed);

        return [
            'data' => \array_map(static fn(array $line): array => $line[2]->jsonWithTime(), $listed),
            'meta' => [
                'total' => \count($lines),
                'limit' => $limit,
                'cursor' => ($hasMore && $last !== false ? $this->streams->cursorAfterLog($last[0], $last[1]) : $now)->encode(),
                'has_more' => $hasMore,
            ],
        ];
    }

    /**
     * @param \Closure(): (LogFilter|string) $filter Made again for each look; a filter, as it was checked already.
     * @param int<1, 100> $count
     */
    private function waitOldest(
        \Closure $filter,
        ?Since $after,
        int $count,
        float $timeout,
        ?ServerRequestInterface $request,
    ): array|Error {
        try {
            $lines = LongPoll::wait(
                $this->stream->state(...),
                function () use ($filter, $after, $count): array {
                    $current = $filter();
                    \assert(!\is_string($current));

                    // All of them: whether more than `count` are left
                    return $this->stream->oldest($current, $after);
                },
                $count,
                $timeout,
                $request,
            );
        } catch (PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

        $hasMore = \count($lines) > $count;
        $lines = \array_slice($lines, 0, $count);
        $last = \end($lines);
        $body = [
            'data' => \array_map(static fn(array $line): array => $line[2]->jsonWithTime(), $lines),
            'meta' => [
                'cursor' => ($hasMore && $last !== false
                    ? $this->streams->cursorAfterLog($last[0], $last[1])
                    : $this->streams->cursor())->encode(),
                'has_more' => $hasMore,
            ],
        ];

        if (\count($lines) < $count) {
            $timedOut = LongPoll::timedOut(\count($lines), $count, $timeout, 'log lines');

            return new Error($timedOut->message, 408, ['message' => $timedOut->message, 'code' => 408, ...$body]);
        }

        return $body;
    }
}
