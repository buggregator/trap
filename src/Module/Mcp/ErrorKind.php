<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp;

use Buggregator\Trap\Support\Match\PatternFailed;

/**
 * The kind of a failed tool call, in `_meta` of its result: code branches on it, the agent reads the message.
 *
 * @see spec/mcp/conventions.md#error-kinds
 *
 * @internal
 */
enum ErrorKind: string
{
    case InvalidArgument = 'invalid_argument';
    case NotFound = 'not_found';
    case LimitExceeded = 'limit_exceeded';
    case Unavailable = 'unavailable';
    case Internal = 'internal';

    /** The `_meta` key of the kind. */
    public const META = 'buggregator.dev/error';

    public static function of(\Throwable $e): self
    {
        return match (true) {
            $e instanceof ToolError => $e->kind,
            $e instanceof PatternFailed => self::LimitExceeded,
            $e instanceof \InvalidArgumentException => self::InvalidArgument,
            default => self::Internal,
        };
    }
}
