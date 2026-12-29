<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\View\EventMatch;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\TimeRange;

/**
 * Which events a tool takes, read by {@see EventFilterArguments} from the arguments. The cheap conditions are
 * checked first, then the fields and the text, see {@see EventMatch}.
 *
 * @internal
 */
final class EventFilter
{
    /**
     * @param list<non-empty-string> $types Any type when empty.
     * @param list<non-empty-string> $projects Project keys; any project when empty.
     */
    public function __construct(
        private readonly EventMatch $match,
        public readonly array $types = [],
        public readonly array $projects = [],
        public readonly TimeRange $time = new TimeRange(),
    ) {}

    public function isEmpty(): bool
    {
        return $this->types === []
            && $this->projects === []
            && $this->time->isUnbounded()
            && $this->match->isEmpty();
    }

    /**
     * @throws PatternFailed When the regular expression of the search fails on the event.
     */
    public function matches(Record $record): bool
    {
        $event = $record->event;

        return ($this->types === [] || \in_array($event->type, $this->types, true))
            && ($this->projects === [] || \in_array($event->projectKey(), $this->projects, true))
            && $this->time->contains($event->timestamp)
            && $this->match->matches($record);
    }
}
