<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\InvalidArgument;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\RequestFailed;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;

/**
 * Requests with the timeout of one client: the client, its queries and its models call through it.
 *
 * @internal
 */
final class Caller
{
    private const KINDS = [
        RequestFailed::INVALID_ARGUMENT,
        RequestFailed::NOT_FOUND,
        RequestFailed::LIMIT_EXCEEDED,
        RequestFailed::TIMEOUT,
        RequestFailed::INTERNAL,
    ];

    /**
     * @param float $timeout Seconds to wait for an answer beyond the time the server is asked to spend; the default
     *        length of a wait.
     */
    public function __construct(
        public readonly Connection $connection,
        public readonly float $timeout,
    ) {}

    /**
     * The JSON object of a request that succeeded.
     *
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     * @param array<non-empty-string, mixed>|null $body
     * @param float $serverTime Seconds the server may spend: the wait asked for and its scan limit.
     *
     * @return array<array-key, mixed>
     *
     * @throws RequestFailed
     * @throws ApiException
     */
    public function json(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        float $serverTime = 0.0,
    ): array {
        $response = $this->send($method, $path, $query, $body, $serverTime);

        return $this->connection->decode($response, "{$method} {$path}");
    }

    /**
     * A wait: its answer, and whether it ran out (`408`), which carries what came.
     *
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     *
     * @return array{array<array-key, mixed>, bool}
     *
     * @throws RequestFailed
     * @throws ApiException
     */
    public function wait(string $path, array $query, float $serverTime): array
    {
        $this->connection->ready($this->timeout);
        $response = $this->connection->send('GET', $path, $query, null, $this->timeout + $serverTime);
        if ($response->status === 408) {
            /** @var mixed $answer */
            $answer = \json_decode($response->body, true);
            if (\is_array($answer) && ($answer['kind'] ?? null) === RequestFailed::TIMEOUT) {
                return [$answer, true];
            }
        }

        return [$this->decodeSucceeded($response, 'GET', $path, $query), false];
    }

    /**
     * The body of a request that succeeded, as it came: a text or the bytes of a file.
     *
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     *
     * @throws RequestFailed
     * @throws ApiException
     */
    public function body(string $path, array $query = []): string
    {
        return $this->send('GET', $path, $query, null, 0.0)->body;
    }

    /**
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     * @param array<non-empty-string, mixed>|null $body
     *
     * @throws RequestFailed
     * @throws ApiException
     */
    private function send(string $method, string $path, array $query, ?array $body, float $serverTime): Response
    {
        // The settings within the client's timeout, not the time a wait may take
        $this->connection->ready($this->timeout);
        $response = $this->connection->send($method, $path, $query, $body, $this->timeout + $serverTime);
        $response->status >= 200 && $response->status < 300 or throw $this->failure($response, $method, $path, $query);

        return $response;
    }

    /**
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     *
     * @return array<array-key, mixed>
     *
     * @throws ApiException
     */
    private function decodeSucceeded(Response $response, string $method, string $path, array $query): array
    {
        $response->status >= 200 && $response->status < 300 or throw $this->failure($response, $method, $path, $query);

        return $this->connection->decode($response, "{$method} {$path}");
    }

    /**
     * An error of the API by its `kind`, `{message, code, kind}`; another answer is no error the client reads.
     *
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     */
    private function failure(Response $response, string $method, string $path, array $query): ApiException
    {
        /** @var mixed $error */
        $error = \json_decode($response->body, true);
        \is_array($error) or $error = [];
        /** @var mixed $text */
        $text = $error['message'] ?? null;
        if (!\is_string($text)) {
            return $this->connection->unexpected($response);
        }

        /** @var mixed $kind */
        $kind = $error['kind'] ?? null;
        // An unknown or missing kind is `internal`: the list grows within a contract version
        $kind = \in_array($kind, self::KINDS, true) ? $kind : RequestFailed::INTERNAL;
        $message = "`{$method} {$path}` failed: " . ($text === '' ? '(no message)' : $text);

        return match ($kind) {
            RequestFailed::INVALID_ARGUMENT => new InvalidArgument($message, $method, $path, $query, $kind, $response->status),
            RequestFailed::NOT_FOUND => new NotFound($message, $method, $path, $query, $kind, $response->status),
            default => new RequestFailed($message, $method, $path, $query, $kind, $response->status),
        };
    }
}
