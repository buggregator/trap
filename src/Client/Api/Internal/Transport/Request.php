<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal\Transport;

/**
 * One HTTP request to the API.
 *
 * @internal
 */
final class Request
{
    /**
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $url The whole URL, with the query, as `http://127.0.0.1:8000/api/events?type=smtp`.
     * @param array<non-empty-string, string> $headers Every header the request carries but `Host`,
     *        `Content-Length` and `Connection`.
     * @param string $body Empty for none.
     * @param float $timeout Seconds for the whole exchange: connecting, sending, and reading the answer.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly string $body,
        public readonly float $timeout,
    ) {}
}
