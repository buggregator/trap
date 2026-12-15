<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Protocol;

/**
 * A JSON-RPC error response to a request.
 *
 * @internal
 */
final class RpcError extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    /** The code MCP gives to `resources/read` of a resource the server does not have. */
    public const RESOURCE_NOT_FOUND = -32002;

    /**
     * @param array<non-empty-string, mixed>|null $data The `data` of the error object; none when null.
     */
    public function __construct(string $message, int $code, public readonly ?array $data = null)
    {
        parent::__construct($message, $code);
    }

    /**
     * @param int<0, max> $size
     * @param int<0, max> $limit
     * @param bool $atLeast The size is unknown: `$size` is the bytes read, one past the limit.
     */
    public static function resourceTooLarge(string $uri, int $size, int $limit, bool $atLeast = false): self
    {
        $has = $atLeast ? "at least $size" : (string) $size;

        return new self(
            "Resource too large: $uri has $has bytes, more than the $limit `resources/read` gives. "
            . 'The web UI downloads it whole.',
            self::INTERNAL_ERROR,
            ['size' => $size, 'limit' => $limit],
        );
    }

    public static function resourceNotFound(string $uri, string $why): self
    {
        return new self("Resource not found: $uri. $why", self::RESOURCE_NOT_FOUND);
    }

    public static function methodNotFound(string $method): self
    {
        return new self("Method not found: $method", self::METHOD_NOT_FOUND);
    }

    public static function invalidParams(string $message): self
    {
        return new self($message, self::INVALID_PARAMS);
    }
}
