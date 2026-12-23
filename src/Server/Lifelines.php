<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server;

use Buggregator\Trap\Server\Config\Lifeline;

/**
 * Connections that keep Trap alive: the process that started Trap holds one open, and the OS closes it however that
 * process dies. Trap stops once the last of them closes; before the first one comes, it runs on.
 *
 * A child that process forks or starts inherits a copy of the socket: the connection closes only with the last copy.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Lifelines
{
    /** @var non-negative-int */
    private int $held = 0;

    private bool $cut = false;

    public function __construct(
        private readonly Lifeline $config,
    ) {}

    public function enabled(): bool
    {
        return $this->config->token !== '';
    }

    /**
     * Whether a connection presented the token of {@see Lifeline::$token}.
     */
    public function accepts(string $token): bool
    {
        return $this->enabled() && \hash_equals($this->config->token, $token);
    }

    public function hold(): void
    {
        ++$this->held;
    }

    public function release(): void
    {
        $this->held > 0 or throw new \LogicException('No lifeline is held.');
        --$this->held;
        $this->held === 0 and $this->cut = true;
    }

    /**
     * Whether the last lifeline closed: Trap is to stop.
     */
    public function isCut(): bool
    {
        return $this->cut;
    }
}
