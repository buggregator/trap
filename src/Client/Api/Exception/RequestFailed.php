<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Exception;

/**
 * The server refused or failed a request, with its `kind`. The subclasses tell the kinds code branches on.
 */
class RequestFailed extends \RuntimeException implements ApiException
{
    /** A missing, malformed or unknown parameter, or a condition that takes nothing. */
    public const INVALID_ARGUMENT = 'invalid_argument';

    /** No item of the given ID. */
    public const NOT_FOUND = 'not_found';

    /** The request asks more than the server does, as a pattern that hits a PCRE limit. */
    public const LIMIT_EXCEEDED = 'limit_exceeded';

    /** A wait that ran out. The client reads it as an answer: it reaches no code. */
    public const TIMEOUT = 'timeout';

    /** Anything else, and a kind the client does not know: the list grows within a contract version. */
    public const INTERNAL = 'internal';

    /**
     * @param non-empty-string $method The HTTP method, as `GET`.
     * @param non-empty-string $path The path of the route, as `/api/events`, without the query.
     * @param array<array-key, mixed> $parameters The parameters of the query, as the client sent them.
     * @param non-empty-string $kind One of the constants of this class; a server may send kinds added later.
     * @param int $status The HTTP status of the answer.
     */
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly string $path,
        public readonly array $parameters,
        public readonly string $kind = self::INTERNAL,
        public readonly int $status = 500,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
