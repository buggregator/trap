<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal\Transport;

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
     * @param string $body The body, decoded from the transfer coding.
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
