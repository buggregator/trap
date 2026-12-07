<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Traffic\Parser;

/**
 * A request body larger than the HTTP parser's limit, as sent or decoded.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class BodyTooLarge extends \LengthException
{
    /**
     * @param int<0, max>|null $unread Bytes of the body the client may still be sending, counted from the end
     *        of the headers: its `Content-Length`, 0 once it is all read, null when unknown, as in a body cut
     *        mid-chunk or one lasting until the connection closes.
     */
    public function __construct(
        string $message,
        public readonly ?int $unread,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
