<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Tracing\Frontend;

use Buggregator\Trap\Module\Frontend\EventFiles;
use Buggregator\Trap\Module\Frontend\Http\EventAssets;
use Buggregator\Trap\Module\Sentry\Frame\EnvelopeItem;
use Buggregator\Trap\Module\Sentry\Frame\SentryEnvelope;
use Buggregator\Trap\Module\Sentry\Frontend\EnvelopeMapper;
use Buggregator\Trap\Module\Tracing\Frontend\TelemetryMapper;
use Buggregator\Trap\Module\Tracing\Frontend\TraceApi;
use Buggregator\Trap\Module\Tracing\Http\OtlpTrap\JsonTracesDecoder;
use Buggregator\Trap\Module\Tracing\Mcp\GetTrace;
use Buggregator\Trap\Module\Tracing\TraceRead;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Telemetry\Batch;
use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(TraceApi::class)]
#[Covers(TraceRead::class)]
#[Covers(EventFiles::class)]
#[Covers(EventAssets::class)]
#[Test]
final class TraceApiTest
{
    private const OTLP_TRACE = '382bfca057473920912cab0a4ed95abe';
    private const SENTRY_TRACE = '5b8efff798038103d269b633813fc60c';

    public function testTextIsTheTextOfTraceGet(): void
    {
        $trap = self::trap();

        $response = $trap->get(TraceApi::class)->text(\strtoupper(self::OTLP_TRACE));

        Assert::same($response->getStatusCode(), 200);
        Assert::same((string) $response->getBody(), $trap->get(GetTrace::class)->call(['trace_id' => self::OTLP_TRACE]));
        Assert::string((string) $response->getBody())->startsWith('trace ' . self::OTLP_TRACE . ', 4 spans');
        Assert::same($response->getHeaderLine('Content-Type'), 'text/plain; charset=utf-8');
        Assert::same($response->getHeaderLine('X-Content-Type-Options'), 'nosniff');
        Assert::same($response->getHeaderLine('Cache-Control'), 'no-cache');
    }

    public function testTextIsCutAtMaxLength(): void
    {
        $text = (string) self::trap()->get(TraceApi::class)->text(self::OTLP_TRACE, max_length: '100')->getBody();

        Assert::same(\mb_strlen(\strstr($text, "\n\n[Truncated", true)), 100);
        Assert::string($text)->contains('[Truncated: 100 of ');
    }

    #[DataSet(['99'])]
    #[DataSet(['ten'])]
    #[DataSet(['-100'])]
    #[DataSet([''])]
    #[DataSet(['1234567890123456789'])]
    public function testTextRefusesMaxLengthItCannotRead(string $maxLength): void
    {
        $response = self::trap()->get(TraceApi::class)->text(self::OTLP_TRACE, max_length: $maxLength);

        Assert::same($response->getStatusCode(), 400);
        Assert::same(self::json($response), ['message' => 'max_length: a whole number from 100', 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testSpansAreTheObjectOfTraceGet(): void
    {
        $trap = self::sentryTrap();

        $response = $trap->get(TraceApi::class)->spans(self::SENTRY_TRACE);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('Cache-Control'), 'no-cache');
        $spans = self::json($response);
        Assert::same(
            $spans,
            \json_decode(\json_encode(
                $trap->get(GetTrace::class)->call(['trace_id' => self::SENTRY_TRACE, 'format' => 'spans']),
                \JSON_THROW_ON_ERROR,
            ), true, flags: \JSON_THROW_ON_ERROR),
        );
        Assert::same(\count($spans['spans']), 3);
        Assert::false(\array_key_exists('spans_omitted', $spans));
    }

    #[DataSet(['2', 2], 'fewer than there are')]
    #[DataSet(['3', 3], 'as many as there are')]
    #[DataSet(['2000', 3], 'the most')]
    public function testSpansKeepTheEarliestUpToMaxSpans(string $maxSpans, int $count): void
    {
        $spans = self::json(self::sentryTrap()->get(TraceApi::class)->spans(self::SENTRY_TRACE, max_spans: $maxSpans));

        Assert::same(\count($spans['spans']), $count);
        Assert::same(
            $spans['spans_omitted'] ?? null,
            $count < 3 ? ['reason' => 'too_many', 'count' => 3, 'limit' => (int) $maxSpans] : null,
        );
    }

    #[DataSet(['0'])]
    #[DataSet(['2001'])]
    #[DataSet(['ten'])]
    #[DataSet(['-1'])]
    #[DataSet([''])]
    #[DataSet(['1.5'])]
    public function testSpansRefuseMaxSpansItCannotRead(string $maxSpans): void
    {
        $response = self::sentryTrap()->get(TraceApi::class)->spans(self::SENTRY_TRACE, max_spans: $maxSpans);

        Assert::same($response->getStatusCode(), 400);
        Assert::same(self::json($response), ['message' => 'max_spans: a whole number from 1 to 2000', 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testProjectNarrowsTheTrace(): void
    {
        $trap = new Trap();
        $shop = new Batch('shop');
        $shop->transactions[] = new Transaction('t1', 'shop', self::OTLP_TRACE, 'a0', null, 'GET /', 'http.server', 'ok', 1.0, 2.0, Source::Sentry, 'web');
        $billing = new Batch('billing');
        $billing->transactions[] = new Transaction('t2', 'billing', self::OTLP_TRACE, 'b0', 'a1', 'POST /pay', 'http.server', 'ok', 1.2, 1.5, Source::Sentry, 'pay');
        $trap->get(TelemetryStore::class)->add($shop);
        $trap->get(TelemetryStore::class)->add($billing);
        $api = $trap->get(TraceApi::class);

        Assert::same(self::json($api->spans(self::OTLP_TRACE, 'billing'))['transaction']['id'], 't2');
        Assert::same(self::json($api->spans(self::OTLP_TRACE))['transaction']['id'], 't1');
        Assert::same(
            (string) $api->text(self::OTLP_TRACE, 'billing')->getBody(),
            $trap->get(GetTrace::class)->call(['trace_id' => self::OTLP_TRACE, 'project' => 'billing']),
        );
        Assert::string((string) $api->text(self::OTLP_TRACE, 'billing')->getBody())->contains('project billing,');
    }

    #[DataSet(['ffff', null, 'No trace with ID `ffff`: it may have been dropped. GET /api/traces/find lists the current ones.'], 'unknown trace')]
    #[DataSet(['ffff', 'shop', 'No trace with ID `ffff`: it may have been dropped. GET /api/traces/find lists the current ones.'], 'unknown trace of a project')]
    #[DataSet([self::OTLP_TRACE, 'none', 'No trace with ID `' . self::OTLP_TRACE . '` in project `none`: it may have been dropped. GET /api/traces/find lists the current ones.'], 'none of the project')]
    public function testUnknownTraceIsNotFound(string $traceId, ?string $project, string $message): void
    {
        $api = self::trap()->get(TraceApi::class);

        foreach ([$api->text($traceId, $project), $api->spans($traceId, $project)] as $response) {
            Assert::same($response->getStatusCode(), 404);
            Assert::same(self::json($response), ['message' => $message, 'code' => 404, 'kind' => 'not_found']);
        }
    }

    public function testEmptyProjectIsRefused(): void
    {
        $api = self::trap()->get(TraceApi::class);

        foreach ([$api->text(self::OTLP_TRACE, ''), $api->spans(self::OTLP_TRACE, '')] as $response) {
            Assert::same($response->getStatusCode(), 400);
            Assert::same(self::json($response), ['message' => 'project: empty, leave it out for the whole trace', 'code' => 400, 'kind' => 'invalid_argument']);
        }
    }

    public function testRoutesAnswerOverHttp(): void
    {
        $trap = self::trap();
        $assets = $trap->get(EventAssets::class);
        $next = static fn(): never => throw new \LogicException('Not routed');
        $base = '/api/traces/' . self::OTLP_TRACE;

        $text = $assets->handle(new ServerRequest('GET', "$base/text?max_length=200"), $next);
        $spans = $assets->handle(new ServerRequest('GET', "$base/spans?max_spans=1"), $next);
        $bad = $assets->handle(new ServerRequest('GET', "$base/spans?max_spans[]=1"), $next);

        Assert::same($text->getStatusCode(), 200);
        Assert::string((string) $text->getBody())->contains('[Truncated: 200 of ');
        Assert::same(\count(self::json($spans)['spans']), 1);
        Assert::same($bad->getStatusCode(), 400);
    }

    #[DataSet(['text', 'max_spans=5', 'max_spans: unknown parameter'], 'a parameter of the spans')]
    #[DataSet(['spans', 'max_length=200', 'max_length: unknown parameter'], 'a parameter of the text')]
    #[DataSet(['spans', 'max_span=5', 'max_span: unknown parameter'], 'a typo')]
    #[DataSet(['text', 'format=spans', 'format: unknown parameter'], 'an argument of the tool')]
    #[DataSet(['text', 'project=shop&project=default', 'project: given more than once'], 'a project twice')]
    #[DataSet(['spans', 'max_spans=1&max_spans=2', 'max_spans: given more than once'], 'a number twice')]
    public function testRefusesAParameterItDoesNotTakeOrTakesOnce(string $route, string $query, string $message): void
    {
        $response = self::trap()->get(EventAssets::class)->handle(
            new ServerRequest('GET', '/api/traces/' . self::OTLP_TRACE . "/{$route}?{$query}"),
            static fn(): never => throw new \LogicException('Not routed'),
        );

        Assert::same($response->getStatusCode(), 400);
        Assert::same(self::json($response), ['message' => $message, 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testTakesItsOwnParametersOnce(): void
    {
        $api = self::trap()->get(TraceApi::class);
        $request = static fn(string $query): ServerRequest => new ServerRequest('GET', "/api/traces/x?{$query}");

        Assert::same($api->text(self::OTLP_TRACE, 'default', '200', $request('project=default&max_length=200'))->getStatusCode(), 200);
        Assert::same($api->spans(self::OTLP_TRACE, 'default', '2', $request('project=default&max_spans=2'))->getStatusCode(), 200);
    }

    private static function json(ResponseInterface $response): array
    {
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');

        return \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function trap(): Trap
    {
        $trap = new Trap();
        $trap->get(TelemetryMapper::class)->map((new JsonTracesDecoder())->decode(
            (string) \file_get_contents(Info::TRAP_ROOT . '/tests/Stub/otlp-traces.json'),
            new \DateTimeImmutable(),
        ));

        return $trap;
    }

    /**
     * A Sentry transaction with three spans.
     */
    private static function sentryTrap(): Trap
    {
        $spans = [];
        foreach ([1, 2, 3] as $i) {
            $spans[] = [
                'span_id' => \str_repeat((string) $i, 16),
                'parent_span_id' => 'aaaaaaaaaaaaaaaa',
                'op' => 'db.sql.query',
                'description' => "SELECT $i",
                'start_timestamp' => 1_700_000_000.0 + $i / 100,
                'timestamp' => 1_700_000_000.0 + $i / 100 + 0.002,
            ];
        }
        $trap = new Trap();
        $trap->get(EnvelopeMapper::class)->map(new SentryEnvelope([], [new EnvelopeItem(['type' => 'transaction'], [
            'event_id' => 'e1',
            'transaction' => 'GET /cart',
            'server_name' => 'checkout-api',
            'contexts' => ['trace' => ['trace_id' => self::SENTRY_TRACE, 'span_id' => 'aaaaaaaaaaaaaaaa', 'op' => 'http.server', 'status' => 'ok']],
            'start_timestamp' => 1_700_000_000.0,
            'timestamp' => 1_700_000_000.25,
            'spans' => $spans,
        ])], project: 'shop'));

        return $trap;
    }
}
