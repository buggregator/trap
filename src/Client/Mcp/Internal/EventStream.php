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

    private bool $afterCr = false;

    /**
     * @return list<string> The `data` of each event the bytes completed, its lines joined by `\n`.
     */
    public function feed(string $bytes): array
    {
        // A CR that ended the last read is a whole line break: the LF of a CRLF split between two reads goes
        if ($bytes === '') {
            return [];
        }
        if ($this->afterCr && \str_starts_with($bytes, "\n")) {
            $bytes = \substr($bytes, 1);
        }
        $this->afterCr = \str_ends_with($bytes, "\r");

        $this->buffer .= $bytes;
        $events = [];
        while (\preg_match('/\r\n|\n|\r/', $this->buffer, $match, \PREG_OFFSET_CAPTURE) === 1) {
            [$break, $offset] = $match[0];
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
