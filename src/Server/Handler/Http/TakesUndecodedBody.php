<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Handler\Http;

/**
 * A {@see Middleware} that answers a request whose body stays in a content coding the server can't decode,
 * see {@see \Buggregator\Trap\Server\Traffic\Parser\Http::UNDECODED_CODING}. Any other middleware that answers
 * such a request is overruled with 415.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
interface TakesUndecodedBody extends Middleware {}
