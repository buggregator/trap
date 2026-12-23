<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Traffic\Dispatcher;

use Buggregator\Trap\Server\Lifelines;
use Buggregator\Trap\Server\Traffic\Dispatcher;
use Buggregator\Trap\Server\Traffic\StreamClient;

/**
 * Takes the lifeline of the process that started Trap, see {@see Lifelines}.
 *
 * The client sends `TRAP-LIFELINE/1 <token>\n` and then nothing, keeping the connection open. Trap answers
 * `TRAP-LIFELINE/1 OK\n` to the token of `TRAP_LIFELINE`, and closes the connection unanswered on another one. No
 * other protocol of Trap starts so: no HTTP method, no JSON, a dash and a space outside base64, no NUL.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Lifeline implements Dispatcher
{
    public const MARKER = 'TRAP-LIFELINE/1 ';
    public const ANSWER = self::MARKER . "OK\n";

    /** Seconds a client may stop in the middle of the marker before it is given up */
    public const SILENCE = 1.0;

    /** Bytes of the first line read at most: the token is far shorter */
    private const MAX_LINE = 1024;

    public function __construct(
        private readonly Lifelines $lifelines,
    ) {}

    #[\Override]
    public function dispatch(StreamClient $stream): iterable
    {
        $line = self::readLine($stream);
        if ($line === null || !$this->lifelines->accepts(\substr($line, \strlen(self::MARKER)))) {
            $stream->disconnect();
            return [];
        }

        $this->lifelines->hold();
        try {
            $stream->sendData(self::ANSWER);
            // Drops whatever else comes, until the connection closes
            \iterator_count($stream->getIterator());
        } finally {
            $this->lifelines->release();
        }

        return [];
    }

    #[\Override]
    public function detect(string $data, float $silence): ?bool
    {
        if (!$this->lifelines->enabled()) {
            return false;
        }
        if (\str_starts_with($data, self::MARKER)) {
            return true;
        }

        return \str_starts_with(self::MARKER, $data) && $silence <= self::SILENCE ? null : false;
    }

    /**
     * @return string|null The first line without its line feed; null when the stream ends before it, or it runs past
     *         {@see MAX_LINE}.
     */
    private static function readLine(StreamClient $stream): ?string
    {
        while (true) {
            $data = $stream->getData();
            $end = \strpos($data, "\n");
            if ($end !== false) {
                return $end > self::MAX_LINE ? null : \substr($data, 0, $end);
            }
            if (\strlen($data) > self::MAX_LINE || $stream->isDisconnected()) {
                return null;
            }
            $stream->waitData();
        }
    }
}
