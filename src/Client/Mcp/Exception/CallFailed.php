<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * The server refused or failed a call. The subclasses tell the kinds code branches on.
 */
class CallFailed extends \RuntimeException implements McpException
{
    /** A missing, malformed or unknown argument, or a condition that takes nothing. */
    public const INVALID_ARGUMENT = 'invalid_argument';

    /** No item of the given ID. */
    public const NOT_FOUND = 'not_found';

    /** The call asks more than the server does, as a pattern that hits a PCRE limit. */
    public const LIMIT_EXCEEDED = 'limit_exceeded';

    /** The feature the tool needs is off. */
    public const UNAVAILABLE = 'unavailable';

    /** Anything else, and a kind the client does not know: the list grows within a contract version. */
    public const INTERNAL = 'internal';

    /**
     * @param 'tools/call'|'resources/read' $method
     * @param non-empty-string $target The tool name, or the URI of the resource.
     * @param array<array-key, mixed> $arguments The arguments of the tool; empty for a resource.
     * @param non-empty-string $kind One of the constants of this class; a server may send kinds added later.
     */
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly string $target,
        public readonly array $arguments,
        public readonly string $kind = self::INTERNAL,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
