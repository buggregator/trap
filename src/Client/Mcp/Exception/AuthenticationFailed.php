<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * The server answered `401`: it asks for a token, and the request carried none or a wrong one.
 */
final class AuthenticationFailed extends ConnectionFailed
{
    /**
     * @param bool $tokenSent Whether the request carried a token, which the server refused then.
     */
    public function __construct(
        string $message,
        public readonly bool $tokenSent,
    ) {
        parent::__construct($message, 401);
    }
}
