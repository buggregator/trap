<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server;

use Buggregator\Trap\Server\Config\Lifeline;

/**
 * Connections that keep Trap alive: the process that started Trap holds one open, and the OS closes it however that
 * process dies. Trap stops once the last of them closes, or when none comes within {@see Lifeline::$wait}.
 *
 * A child that process forks holds a copy of the socket, as may one it starts: the connection closes only with the
 * last copy.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Lifelines
{
    /** @var non-negative-int */
    private int $held = 0;

    private bool $cut = false;
    private bool $came = false;
    private bool $cancelled = false;

    /** Seconds of {@see \microtime()} the first lifeline is due by */
    private readonly float $dueBy;

    public function __construct(
        private readonly Lifeline $config,
    ) {
        $this->dueBy = \microtime(true) + $config->wait;
    }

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
        $this->came = true;
    }

    public function release(): void
    {
        $this->held > 0 or throw new \LogicException('No lifeline is held.');
        --$this->held;
        $this->held === 0 and $this->cut = true;
    }

    /**
     * Trap stops by other means, as Ctrl+C: closed lifelines and a missed one no longer stop it.
     */
    public function cancel(): void
    {
        $this->cancelled = true;
    }

    /**
     * Why Trap is to stop: the last lifeline closed, or lifelines are on and none came in time; null while it runs on.
     *
     * @return non-empty-string|null
     */
    public function stopReason(): ?string
    {
        return match (true) {
            $this->cancelled => null,
            $this->cut => 'The process that started Trap is gone: stopping.',
            $this->enabled() && !$this->came && \microtime(true) >= $this->dueBy
                => \sprintf('No lifeline came within %s s: stopping.', $this->config->wait),
            default => null,
        };
    }
}
