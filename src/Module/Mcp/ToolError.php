<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

/**
 * A failed tool call of the given kind. An argument error needs none: `\InvalidArgumentException` tells it.
 *
 * @internal
 */
final class ToolError extends \RuntimeException
{
    public function __construct(
        public readonly ErrorKind $kind,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * No event, trace, profile or session of the given ID.
     */
    public static function notFound(string $message, ?\Throwable $previous = null): self
    {
        return new self(ErrorKind::NotFound, $message, $previous);
    }

    /**
     * The call asks more than the server does, as a pattern that hits a PCRE limit.
     */
    public static function limitExceeded(string $message, ?\Throwable $previous = null): self
    {
        return new self(ErrorKind::LimitExceeded, $message, $previous);
    }

    /**
     * The feature the tool needs is off.
     */
    public static function unavailable(string $message, ?\Throwable $previous = null): self
    {
        return new self(ErrorKind::Unavailable, $message, $previous);
    }
}
