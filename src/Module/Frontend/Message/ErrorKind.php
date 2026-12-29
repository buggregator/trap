<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Message;

use Buggregator\Trap\Support\Match\PatternFailed;

/**
 * Trap's own `kind` of an error answer of the HTTP API, `{message, code, kind}`: code branches on it, as on the kind
 * of a failed MCP tool call, whose names it takes where they apply; the message is for people. `timeout` is the HTTP
 * API's own: a wait that ran out, whose answer holds what came.
 *
 * @internal
 */
enum ErrorKind: string
{
    case InvalidArgument = 'invalid_argument';
    case NotFound = 'not_found';
    case LimitExceeded = 'limit_exceeded';
    case Timeout = 'timeout';
    case Internal = 'internal';

    public static function ofStatus(int $status): self
    {
        return match ($status) {
            400 => self::InvalidArgument,
            404 => self::NotFound,
            408 => self::Timeout,
            // The failures pushed out by the events limit
            409 => self::LimitExceeded,
            default => self::Internal,
        };
    }

    /**
     * Of a request the server refused: a bad argument, or a pattern that hit a PCRE limit.
     */
    public static function ofRefusal(\Throwable $e): self
    {
        return $e instanceof PatternFailed ? self::LimitExceeded : self::InvalidArgument;
    }
}
