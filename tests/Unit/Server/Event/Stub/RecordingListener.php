<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Event\Stub;

use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\StoreListener;

/**
 * Records the calls as `added:{uuid}`, `updated:{uuid}`, `deleted:{uuid}`, `removed:{uuid}` for an event pushed
 * out or removed by a clear, and `cleared`.
 */
final class RecordingListener implements StoreListener
{
    /** @var list<non-empty-string> */
    public array $calls = [];

    public function added(Record $record): void
    {
        $this->calls[] = 'added:' . $record->event->uuid;
    }

    public function updated(Record $record, Record $previous): void
    {
        $this->calls[] = 'updated:' . $record->event->uuid;
    }

    public function deleted(Record $record, bool $bulk = false): void
    {
        $this->calls[] = ($bulk ? 'removed:' : 'deleted:') . $record->event->uuid;
    }

    public function cleared(): void
    {
        $this->calls[] = 'cleared';
    }
}
