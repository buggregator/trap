<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Acceptance\Support;

use Psr\Log\AbstractLogger;

/**
 * Keeps every record it gets.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, string, array<array-key, mixed>}> Level, message and context of each record. */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
