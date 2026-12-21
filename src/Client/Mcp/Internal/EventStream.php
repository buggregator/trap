<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * Parses `text/event-stream` as it arrives, into the `data` of each event.
 *
 * @internal
 */
final class EventStream
{
    private string $buffer = '';

    /** @var list<string>|null The `data` lines of the event being read; null before its first one. */
    private ?array $data = null;

    /**
     * @return list<string> The `data` of each event the bytes completed, its lines joined by `\n`.
     */
    public function feed(string $bytes): array
    {
        $this->buffer .= $bytes;
        $events = [];
        while (\preg_match('/\r\n|\n|\r/', $this->buffer, $match, \PREG_OFFSET_CAPTURE) === 1) {
            [$break, $offset] = $match[0];
            // The first half of a CRLF split between two reads
            if ($break === "\r" && $offset === \strlen($this->buffer) - 1) {
                break;
            }

            $line = \substr($this->buffer, 0, $offset);
            $this->buffer = \substr($this->buffer, $offset + \strlen($break));
            if ($line === '') {
                $this->data === null or $events[] = \implode("\n", $this->data);
                $this->data = null;
                continue;
            }

            if ($line[0] === ':') {
                continue;
            }

            [$field, $value] = \explode(':', $line, 2) + [1 => ''];
            \str_starts_with($value, ' ') and $value = \substr($value, 1);
            $field === 'data' and $this->data[] = $value;
        }

        return $events;
    }
}
