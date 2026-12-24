<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Stub;

use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Transport;

/**
 * Answers requests from a queue of recorded answers, and keeps the requests.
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
     * The answers of a handshake: `initialize`, then `202` to the notification.
     *
     * @return list<\Closure(Request): Response|Response>
     */
    public static function handshake(
        ?string $contract = '1',
        string $protocol = '2025-11-25',
        ?string $session = null,
    ): array {
        $result = [
            'protocolVersion' => $protocol,
            'serverInfo' => ['name' => 'Buggregator Trap', 'version' => '1.30.0'],
            'capabilities' => ['tools' => ['listChanged' => false]],
        ];
        $contract === null or $result['_meta'] = ['buggregator.dev/contract' => $contract];

        return [self::rpc($result, $session === null ? [] : ['Mcp-Session-Id' => $session]), new Response(202)];
    }

    /**
     * A JSON-RPC result that answers the request's `id`.
     *
     * @param array<array-key, mixed> $result
     * @param array<string, string> $headers
     *
     * @return \Closure(Request): Response
     */
    public static function rpc(array $result, array $headers = []): \Closure
    {
        return static fn(Request $request): Response => new Response(
            200,
            ['Content-Type' => 'application/json'] + $headers,
            \json_encode(['jsonrpc' => '2.0', 'id' => $request->id, 'result' => $result], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return \Closure(Request): Response
     */
    public static function rpcError(int $code, string $message, mixed $data = null): \Closure
    {
        $error = ['code' => $code, 'message' => $message] + ($data === null ? [] : ['data' => $data]);

        return static fn(Request $request): Response => new Response(
            200,
            ['Content-Type' => 'application/json'],
            \json_encode(['jsonrpc' => '2.0', 'id' => $request->id, 'error' => $error], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * A tool result with structured content.
     *
     * @param array<array-key, mixed> $structured
     *
     * @return \Closure(Request): Response
     */
    public static function tool(array $structured): \Closure
    {
        return self::rpc(['content' => [], 'structuredContent' => $structured]);
    }

    /**
     * @return \Closure(Request): Response
     */
    public static function text(string $text): \Closure
    {
        return self::rpc(['content' => [['type' => 'text', 'text' => $text]]]);
    }

    /**
     * @return \Closure(Request): Response
     */
    public static function toolError(string $message, ?string $kind): \Closure
    {
        return self::rpc([
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
        ] + ($kind === null ? [] : ['_meta' => ['buggregator.dev/error' => $kind]]));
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
        $answer = \array_shift($this->answers) ?? throw new \LogicException("No answer for the request {$request->body}");
        $answer instanceof \Throwable and throw $answer;

        return $answer instanceof Response ? $answer : $answer($request);
    }

    /**
     * The JSON-RPC message of a request.
     *
     * @return array<array-key, mixed>
     */
    public function message(int $index): array
    {
        /** @var array<array-key, mixed> */
        return \json_decode($this->requests[$index]->body, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * The arguments of the tool calls, in order.
     *
     * @return list<array<array-key, mixed>>
     */
    public function toolCalls(): array
    {
        $calls = [];
        foreach (\array_keys($this->requests) as $index) {
            $message = $this->message($index);
            if (($message['method'] ?? null) === 'tools/call') {
                /** @var array{name: string, arguments: array<array-key, mixed>} $params */
                $params = $message['params'];
                $calls[] = ['tool' => $params['name']] + $params['arguments'];
            }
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
