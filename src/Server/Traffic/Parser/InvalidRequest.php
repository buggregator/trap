<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Traffic\Parser;

/**
 * A request the HTTP parser can't read. The message never quotes the request: it may carry a secret.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class InvalidRequest extends \InvalidArgumentException
{
    /**
     * @param int<0, max>|null $unread Bytes of the body the client may still be sending: 0 once it is all read,
     *        null when unknown, as for a request whose framing is broken.
     */
    public function __construct(
        string $message,
        public readonly ?int $unread = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
