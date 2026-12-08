<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Traffic\Parser;

/**
 * A request in a transfer coding the server can't undo, answered with 501 before its body is read.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class UnsupportedTransferCoding extends \RuntimeException
{
    public static function of(string $coding): self
    {
        if (\in_array($coding, Http::TRANSFER_CODINGS, true)) {
            return new self(
                "The request is in the transfer coding `{$coding}`: undoing it takes ext-zlib in the PHP that runs Trap.",
            );
        }

        // Quoted only when it is a token, the characters a coding name may have: the header value is the client's
        $name = \preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]{1,32}$/', $coding) === 1 ? "`{$coding}`" : 'unknown';

        return new self("The request is in the transfer coding {$name}, which Trap does not implement.");
    }
}
