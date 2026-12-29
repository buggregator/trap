<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Frontend;

use Buggregator\Trap\Module\Frontend\EventFiles;
use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Tracing\TraceRead;
use Buggregator\Trap\Server\Event\View\EventText;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\RegexpRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\View\TraceSummary;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Trap's own reads of one trace, as the MCP tool `trace_get` gives them: its text and its object for code, of all its
 * projects or of one. The trace page of the web UI, `/api/traces/{id}`, answers only a trace with a root transaction.
 *
 * A parameter the route does not take, or one given twice, is `400`, as `trace_get` refuses an argument of the other
 * format: read as absent, it would give another answer than the one asked for.
 *
 * @internal
 */
final class TraceApi
{
    public function __construct(
        private readonly TraceRead $read,
        private readonly TelemetryStore $store,
    ) {}

    /**
     * The trace as text, as `trace_get` with `format: text` gives it: a header line, the findings, the tree of spans.
     *
     * @param string|null $max_length The most characters, from 100; a longer text is cut with a notice. 50 000 by
     *        default.
     */
    #[RegexpRoute(Method::Get, '#^api/traces/(?<traceId>[\w-]++)/text$#')]
    #[AssertSuccess(Method::Get, 'api/traces/5b8efff798038103d269b633813fc60c/text?project=shop&max_length=200', [
        'traceId' => '5b8efff798038103d269b633813fc60c',
        'project' => 'shop',
        'max_length' => '200',
    ]),
        AssertFail(Method::Get, 'api/traces/5b8efff798038103d269b633813fc60c/text/'),]
    public function text(
        string $traceId,
        #[QueryParam] ?string $project = null,
        #[QueryParam('max_length')] ?string $max_length = null,
        ?ServerRequestInterface $__request = null,
    ): ResponseInterface {
        $refusal = self::refusal($__request, ['project', 'max_length']);
        if ($refusal !== null) {
            return $refusal;
        }

        $maxLength = $max_length === null ? EventText::DEFAULT_LENGTH : EventFiles::maxLength($max_length);
        if ($maxLength === null) {
            return self::error(\sprintf('max_length: a whole number from %d', EventText::MIN_LENGTH), 400);
        }

        return $this->answer(
            $traceId,
            $project,
            fn(TraceSummary $summary, array $projects): ResponseInterface => new Response(
                200,
                [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-cache',
                ],
                $this->read->text($summary, $projects, $maxLength),
            ),
        );
    }

    /**
     * The trace as an object for code, as `trace_get` with `format: spans` gives it.
     *
     * @param string|null $max_spans The most spans, 1 to 2000, the earliest first; `spans_omitted` tells how many
     *        there were. 300 by default.
     */
    #[RegexpRoute(Method::Get, '#^api/traces/(?<traceId>[\w-]++)/spans$#')]
    #[AssertSuccess(Method::Get, 'api/traces/5b8efff798038103d269b633813fc60c/spans?max_spans=10', [
        'traceId' => '5b8efff798038103d269b633813fc60c',
        'project' => null,
        'max_spans' => '10',
    ]),
        AssertFail(Method::Get, 'api/traces//spans'),]
    public function spans(
        string $traceId,
        #[QueryParam] ?string $project = null,
        #[QueryParam('max_spans')] ?string $max_spans = null,
        ?ServerRequestInterface $__request = null,
    ): ResponseInterface {
        $refusal = self::refusal($__request, ['project', 'max_spans']);
        if ($refusal !== null) {
            return $refusal;
        }

        $maxSpans = $max_spans === null ? TraceRead::DEFAULT_MAX_SPANS : self::maxSpans($max_spans);
        if ($maxSpans === null) {
            return self::error(\sprintf('max_spans: a whole number from 1 to %d', TraceRead::MAX_SPANS), 400);
        }

        return $this->answer(
            $traceId,
            $project,
            fn(TraceSummary $summary, array $projects): ResponseInterface => self::json(
                200,
                $this->read->spans($summary, $projects, $maxSpans),
            ),
        );
    }

    /**
     * @return int<1, 2000>|null Null for a value that is no whole number from 1 to the most.
     */
    private static function maxSpans(string $value): ?int
    {
        $spans = (int) $value;
        if (!\ctype_digit($value) || $spans < 1 || $spans > TraceRead::MAX_SPANS) {
            return null;
        }

        /** @var int<1, 2000> Checked above */
        return $spans;
    }

    /**
     * @param list<non-empty-string> $names The parameters of the route.
     */
    private static function refusal(?ServerRequestInterface $request, array $names): ?ResponseInterface
    {
        foreach (EventQuery::params($request?->getUri()->getQuery() ?? '') as $name => $values) {
            if (!\in_array($name, $names, true)) {
                return self::error("{$name}: unknown parameter", 400);
            }

            if (\count($values) > 1) {
                return self::error("{$name}: given more than once", 400);
            }
        }

        return null;
    }

    private static function error(string $message, int $code): ResponseInterface
    {
        return self::json($code, (new Error($message, $code))->jsonSerialize());
    }

    /**
     * @param array<non-empty-string, mixed> $body
     */
    private static function json(int $status, array $body): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
            Json::encode($body),
        );
    }

    /**
     * @param \Closure(TraceSummary, list<non-empty-string>): ResponseInterface $answer
     */
    private function answer(string $traceId, ?string $project, \Closure $answer): ResponseInterface
    {
        if ($project === '') {
            return self::error('project: empty, leave it out for the whole trace', 400);
        }

        $projects = $project === null ? [] : [$project];
        $summary = $this->read->summary($traceId, $projects);
        if ($summary === null) {
            return self::error(\sprintf(
                'No trace with ID `%s`%s: it may have been dropped. GET /api/traces/find lists the current ones.',
                $traceId,
                $project === null || $this->store->trace($traceId) === null ? '' : " in project `$project`",
            ), 404);
        }

        return $answer($summary, $projects);
    }
}
