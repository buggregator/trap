<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Profile;

use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Proto\Frame;
use Internal\Container\Container;

/**
 * The receivers of the profiles other modules carry, by the format of the document.
 *
 * A module that receives a profile asks here instead of naming the module that builds it: without a receiver
 * of the format, it drops the profile.
 *
 * @internal
 */
final class ProfileReceivers
{
    /**
     * The `profile` item of a Sentry envelope, format version 1: the sampled stacks of one transaction.
     */
    public const SENTRY = 'sentry';

    /** @var array<non-empty-string, class-string<ProfileReceiver>> */
    private readonly array $classes;

    /** @var array<non-empty-string, ProfileReceiver> */
    private array $receivers = [];

    /**
     * @param Container $container Creates the receivers, so they share its services.
     */
    public function __construct(
        Modules $modules,
        private readonly Container $container,
    ) {
        $classes = [];
        foreach ($modules->implementing(ProvidesProfileReceivers::class) as $module) {
            foreach ($module->profileReceivers() as $format => $class) {
                isset($classes[$format]) and throw new \LogicException(
                    \sprintf('The profile format `%s` of %s is already taken by %s.', $format, $class, $classes[$format]),
                );
                $classes[$format] = $class;
            }
        }

        $this->classes = $classes;
    }

    public function accepts(string $format): bool
    {
        return isset($this->classes[$format]);
    }

    /**
     * @param non-empty-string $format
     * @param array $document The decoded document.
     *
     * @return Frame|null Null without a receiver of the format, or when the document holds nothing to show.
     *
     * @throws \Throwable When the document is not a valid profile or the profile can't be built now.
     */
    public function receive(string $format, array $document, \DateTimeImmutable $time): ?Frame
    {
        $class = $this->classes[$format] ?? null;
        if ($class === null) {
            return null;
        }

        $receiver = $this->receivers[$format] ??= $this->container->get($class);
        return $receiver->receive($document, $time);
    }
}
