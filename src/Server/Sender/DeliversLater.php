<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Sender;

use Buggregator\Trap\Server\Processable;

/**
 * A sender that queues what {@see \Buggregator\Trap\Server\Sender::send()} gets and delivers it in its
 * {@see Processable::process()}, as one that writes to a remote server.
 *
 * @internal
 */
interface DeliversLater extends Processable
{
    /**
     * Whether frames it got are not delivered yet: Trap on its way out runs it a moment longer.
     */
    public function isDelivering(): bool;
}
