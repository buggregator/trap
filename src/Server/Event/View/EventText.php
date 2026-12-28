<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;

/**
 * An event as text to read: a header line with its type, UUID, time, project and state, its summary, then the text of
 * its {@see EventViews}. The MCP tool `event_get` and `GET /api/event/{uuid}/text` give it.
 *
 * @internal
 */
final class EventText
{
    /** Characters of the text when the client sets no limit. */
    public const DEFAULT_LENGTH = 50_000;

    /** The fewest characters a client may ask for. */
    public const MIN_LENGTH = 100;

    public function __construct(
        private readonly EventStore $store,
        private readonly TextCache $texts,
    ) {}

    /**
     * Cuts the text to `$maxLength` characters and tells how to get more.
     *
     * @param int|null $length Characters of the whole text when `$text` is only its start, at least `$maxLength`
     *        characters of it; null when `$text` is whole.
     * @param bool $more The whole text is longer than `$length`: it was not built past the limit.
     */
    public static function cut(string $text, int $maxLength, ?int $length = null, bool $more = false): string
    {
        $length ??= \mb_strlen($text);
        if ($length <= $maxLength && !$more) {
            return $text;
        }

        $total = $more ? "at least $length" : $length;
        return \mb_substr($text, 0, $maxLength)
            . "\n\n[Truncated: $maxLength of $total characters shown. Call again with a larger `max_length` for more.]";
    }

    /**
     * ISO 8601 in UTC with milliseconds, cut rather than rounded: the shown time is not later than the event.
     *
     * @param float $timestamp Unix time in seconds.
     */
    public static function time(float $timestamp): string
    {
        $micros = (int) \round($timestamp * 1e6);
        $time = \DateTimeImmutable::createFromFormat(
            'U.u',
            \sprintf('%d.%06d', \intdiv($micros, 1_000_000), $micros % 1_000_000),
        );

        return $time === false ? '' : $time->format('Y-m-d\TH:i:s.vP');
    }

    /**
     * @param int<0, max> $maxLength The most characters, the header included; a longer text is cut with a notice.
     */
    public function of(Record $record, int $maxLength = self::DEFAULT_LENGTH): string
    {
        $event = $record->event;
        $state = \implode('', [
            // A key from a log context or a JSON body may hold line breaks or backticks: the header stays one line
            $event->replaceKey === null ? '' : \sprintf(
                ', updated in place by replace key `%s`',
                (string) \preg_replace('/[\x00-\x1F\x7F`]+/', ' ', $event->replaceKey),
            ),
            $event->sticky ? ', sticky' : '',
            $this->store->isPinned($event->uuid) ? ', pinned' : '',
        ]);
        $header = \sprintf(
            "%s event %s at %s, project %s%s\n%s\n\n",
            $event->type,
            $event->uuid,
            self::time($event->timestamp),
            $event->projectKey(),
            $state,
            $this->texts->summary($record),
        );
        $headerLength = \mb_strlen($header);
        // Enough for the cut, which counts the header in
        [$text, $length] = $this->texts->prefix($record, $maxLength);

        return self::cut($header . $text, $maxLength, $headerLength + $length);
    }
}
