<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Stub;

use Buggregator\Trap\Client\Api\Internal\Transport\Request;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Internal\Transport\Transport;

/**
 * Answers requests from a queue of recorded answers, and keeps the requests.
 *
 * A client reads `GET /api/settings` before its first other request: queue {@see settings()} first.
 */
final class FakeTransport implements Transport
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response|\Throwable|\Closure(Request): Response> */
    private array $answers = [];

    /**
     * @param Response|\Throwable|\Closure(Request): Response ...$answers
     */
    public function __construct(Response|\Throwable|\Closure ...$answers)
    {
        $this->push(...$answers);
    }

    /**
     * The answer of `GET /api/settings` of a Trap of the API version.
     */
    public static function settings(?string $api = '1', string $version = '1.31.0-trap'): Response
    {
        return self::json(['version' => $version] + ($api === null ? [] : ['api' => ['version' => $api]]));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'] + $headers,
            \json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    /**
     * A list or a wait answer: `{data, meta: {cursor, has_more}}`, with more `meta`.
     *
     * @param list<array<array-key, mixed>> $items
     * @param array<string, mixed> $meta
     */
    public static function page(array $items, string $cursor, bool $hasMore = false, array $meta = [], int $status = 200): Response
    {
        return self::json(['data' => $items, 'meta' => ['cursor' => $cursor, 'has_more' => $hasMore] + $meta], $status);
    }

    /**
     * The `408` of a wait that ran out, with what came.
     *
     * @param list<array<array-key, mixed>> $items
     */
    public static function timedOut(array $items, string $cursor, bool $hasMore = false): Response
    {
        return self::json([
            'message' => 'timeout: 0 of 1 matching items after 1s',
            'code' => 408,
            'kind' => 'timeout',
            'data' => $items,
            'meta' => ['cursor' => $cursor, 'has_more' => $hasMore],
        ], 408);
    }

    public static function text(string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'text/plain; charset=utf-8'], $body);
    }

    /**
     * An error of the API, `{message, code, kind}`.
     */
    public static function error(int $status, string $message, ?string $kind): Response
    {
        return self::json(['message' => $message, 'code' => $status] + ($kind === null ? [] : ['kind' => $kind]), $status);
    }

    /**
     * One request, as {@see calls()} gives it.
     *
     * @return array{method: string, path: string, query: array<string, string|list<string>>, body: mixed}
     */
    public static function describe(Request $request): array
    {
        $parts = \parse_url($request->url);
        $query = [];
        foreach (\explode('&', $parts['query'] ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = \explode('=', $pair, 2) + [1 => ''];
            $name = \rawurldecode($name);
            $value = \rawurldecode($value);
            if (!\array_key_exists($name, $query)) {
                $query[$name] = $value;
            } else {
                $query[$name] = [...(array) $query[$name], $value];
            }
        }

        return [
            'method' => $request->method,
            'path' => \rawurldecode($parts['path'] ?? ''),
            'query' => $query,
            'body' => $request->body === '' ? null : \json_decode($request->body, true, 512, \JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param Response|\Throwable|\Closure(Request): Response ...$answers
     */
    public function push(Response|\Throwable|\Closure ...$answers): self
    {
        foreach ($answers as $answer) {
            $this->answers[] = $answer;
        }

        return $this;
    }

    #[\Override]
    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $answer = \array_shift($this->answers)
            ?? throw new \LogicException("No answer for the request {$request->method} {$request->url}");
        $answer instanceof \Throwable and throw $answer;

        return $answer instanceof Response ? $answer : $answer($request);
    }

    /**
     * The requests but those of the settings, as `GET /api/events` with their query: a repeated name holds a list.
     *
     * @return list<array{method: string, path: string, query: array<string, string|list<string>>, body: mixed}>
     */
    public function calls(): array
    {
        $calls = [];
        foreach ($this->requests as $request) {
            $call = self::describe($request);
            $call['path'] === '/api/settings' or $calls[] = $call;
        }

        return $calls;
    }

    /**
     * How many answers are left unused.
     */
    public function left(): int
    {
        return \count($this->answers);
    }
}
