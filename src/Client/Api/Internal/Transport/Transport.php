<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal\Transport;

use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;

/**
 * Sends one HTTP request and returns its answer, whatever its status.
 *
 * The client builds the requests and reads the answers; a transport moves bytes. The default one is
 * {@see StreamTransport}; tests plug in a fake one.
 *
 * @internal
 */
interface Transport
{
    /**
     * @throws ConnectionFailed Without a status, when no answer came: the connection was refused or reset, or the
     *         answer took longer than {@see Request::$timeout}.
     */
    public function send(Request $request): Response;
}
