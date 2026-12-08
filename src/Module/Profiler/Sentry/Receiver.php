<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Sentry;

use Buggregator\Trap\Module\Profiler\BuildLock;
use Buggregator\Trap\Module\Profiler\Compaction\Report;
use Buggregator\Trap\Module\Profiler\Frame;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Profile\ProfileReceiver;
use Buggregator\Trap\Support\TimeSlice;

/**
 * Builds the profiles the Sentry module finds in envelopes, one at a time with the other builds.
 *
 * @internal
 */
final class Receiver implements ProfileReceiver
{
    public function __construct(
        private readonly ProfileBuilder $builder,
        private readonly BuildLock $lock,
        private readonly Logger $logger,
    ) {}

    #[\Override]
    public function receive(array $document, \DateTimeImmutable $time): ?Frame
    {
        $profile = $this->lock->run(
            fn(): ?Profile => $this->builder->createProfile($document, $time, new TimeSlice()),
        );
        if ($profile === null) {
            return null;
        }

        /** @var mixed $compacted */
        $compacted = $profile->metadata['compacted'] ?? null;
        \is_array($compacted) and $this->logger->warning(
            'Sentry profile: the profile is compacted to %d call tree nodes: %s.',
            (int) ($compacted['limit'] ?? 0),
            Report::summarize($compacted),
        );

        return new Frame(
            payload: Frame\Payload::new(
                type: Frame\Type::Sentry,
                callsProvider: static fn(): Profile => $profile,
            ),
            time: $time,
        );
    }
}
