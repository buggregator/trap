<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal\Transport;

/**
 * The answer to a {@see Request}.
 *
 * @internal
 */
final class Response
{
    /** @var array<lowercase-string, string> */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers The names in any case; the values of a repeated header joined by `, `.
     * @param string $body The JSON-RPC message: the body, or the `data` of the matching event of an event stream.
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = '',
    ) {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[\strtolower($name)] = $value;
        }
        $this->headers = $lower;
    }

    public function header(string $name): ?string
    {
        return $this->headers[\strtolower($name)] ?? null;
    }
}
