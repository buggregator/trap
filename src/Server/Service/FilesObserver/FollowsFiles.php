<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Service\FilesObserver;

use Buggregator\Trap\Server\Proto\Frame;

/**
 * A converter that reads a file as it is written, and makes frames of it before it is complete.
 *
 * A file removed while it is followed is converted with its last state then: the converter ends what it started.
 *
 * @internal
 */
interface FollowsFiles
{
    /**
     * Called on each check of a file being written, before {@see FrameConverter::isReady()}.
     *
     * @return iterable<int, Frame>
     */
    public function follow(FileInfo $file): iterable;
}
