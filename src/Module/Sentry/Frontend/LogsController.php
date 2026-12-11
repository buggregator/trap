<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Sentry\Frontend\Api\Json;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;

/**
 * The one log stream of the Logs page, as buggregator/server answers it: Monolog records of the feed, and the Sentry
 * and OpenTelemetry logs of the {@see TelemetryStore}, with one level vocabulary, {@see LogLine::LEVELS}.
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
        private readonly EventStore $events,
        private readonly TelemetryStore $telemetry,
    ) {}

    /**
     * A page of log lines, the newest first.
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
    ): array|Error {
        $filter = LogFilter::fromQuery($project, $window, $from, $to, $source, $level, $channel, $service, $traceId, $spanId, $search);
        if (\is_string($filter)) {
            return new Error($filter, 400);
        }

        $result = Json::page($this->lines($filter), Json::pageNumber($page), Json::limit($limit, 100));
        $result['data'] = \array_map(static fn(LogLine $line): array => $line->json(), $result['data']);

        return $result;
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
            foreach ($this->lines($filter, $facet) as $line) {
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
            $this->lines($filter),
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
     * @param LogFilter::FACET_*|null $skip The facet whose own filter is left out.
     * @return list<LogLine> The newest first; among equal times, the last received first.
     */
    private function lines(LogFilter $filter, ?string $skip = null): array
    {
        $lines = [];
        if ($filter->wants(LogLine::MONOLOG, $skip)) {
            // The store iterates from the newest event
            foreach ($this->events as $event) {
                if ($event->type !== LogLine::MONOLOG || !$filter->scope->contains($event->projectKey(), $event->timestamp)) {
                    continue;
                }

                $line = LogLine::fromEvent($event);
                $line !== null && $filter->matches($line, $skip) and $lines[] = $line;
            }
            $lines = \array_reverse($lines);
        }

        foreach ($this->telemetry->logs() as $log) {
            if (!$filter->wants($log->source->value, $skip) || !$filter->scope->contains($log->project, $log->time)) {
                continue;
            }

            $line = LogLine::fromLog($log);
            $filter->matches($line, $skip) and $lines[] = $line;
        }

        // usort is stable: lines of equal times keep the order of arrival within a source, reversed
        $lines = \array_reverse($lines);
        \usort($lines, static fn(LogLine $a, LogLine $b): int => ($b->time ?? 0) <=> ($a->time ?? 0));

        return $lines;
    }
}
