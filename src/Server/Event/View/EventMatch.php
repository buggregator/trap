<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Support\Match\FieldValue;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;

/**
 * The conditions on the fields and the text of an event, as `where` and a search give them. The fields are checked
 * first, and the text view is searched only for an event whose summary does not hold all the searched words.
 *
 * @internal
 */
final class EventMatch
{
    /**
     * @param array<non-empty-string, list<\Closure(scalar): bool>> $where Field name => checks of a value of the
     *        field, any of which must pass; see {@see FieldValue::check()}.
     */
    public function __construct(
        private readonly EventViews $views,
        private readonly TextCache $texts,
        private readonly array $where = [],
        private readonly ?TextMatch $search = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->where === [] && $this->search === null;
    }

    /**
     * @throws PatternFailed When the regular expression of the search fails on the event.
     */
    public function matches(Record $record): bool
    {
        return $this->matchesFields($record) && $this->matchesText($record);
    }

    /**
     * @param list<\Closure(scalar): bool> $checks
     * @param scalar|list<scalar> $values A field of a list passes when any of its values does.
     */
    private static function anyPasses(array $checks, mixed $values): bool
    {
        foreach (\is_array($values) ? $values : [$values] as $value) {
            foreach ($checks as $check) {
                if ($check($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function matchesFields(Record $record): bool
    {
        // Without a condition the fields are not even read
        return $this->where === [] || $this->fieldsPass($this->views->fields($record->event));
    }

    /**
     * @param array<string, scalar|list<scalar>> $fields
     */
    private function fieldsPass(array $fields): bool
    {
        foreach ($this->where as $name => $checks) {
            if (!self::anyPasses($checks, $fields[$name] ?? [])) {
                return false;
            }
        }

        return true;
    }

    private function matchesText(Record $record): bool
    {
        return $this->search === null || $this->search->matches(
            $this->texts->summary($record),
            fn(): string => $this->texts->searchable($record),
        );
    }
}
