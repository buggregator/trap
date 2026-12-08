<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Profile;

use Buggregator\Trap\Server\Proto\Frame;

/**
 * Builds a profile from a document that another module received inside its own protocol, such as the `profile` item
 * of a Sentry envelope. The caller sends the returned frame on, as if it had made it.
 *
 * Called in the fiber of the request that brought the document: the build may let the other fibers run.
 *
 * @internal
 */
interface ProfileReceiver
{
    /**
     * @param array $document The decoded document.
     * @param \DateTimeImmutable $time When the document came.
     *
     * @return Frame|null Null when the document holds nothing to show, such as a profile of a single sample.
     *
     * @throws \Throwable When the document is not a valid profile or the profile can't be built now.
     */
    public function receive(array $document, \DateTimeImmutable $time): ?Frame;
}
