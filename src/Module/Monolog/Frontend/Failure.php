<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Monolog\Frontend;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\FailureDetector;

/**
 * A Monolog record of the level `ERROR` or above, by `level_name` or by the number in `level`, as Buggregator Server
 * reads it.
 *
 * @internal
 */
final class Failure implements FailureDetector
{
    /** Monolog's number of `ERROR`: the levels above are higher */
    private const ERROR = 400;

    private const NAMES = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    /**
     * @return non-empty-string|null `channel.LEVEL: message`.
     */
    #[\Override]
    public function failure(Event $event): ?string
    {
        $record = $event->payload;
        if ($event->type !== 'monolog' || !\is_array($record)) {
            return null;
        }

        /** @var mixed $name */
        $name = $record['level_name'] ?? null;
        $name = \is_string($name) ? \strtoupper($name) : '';
        if (!\in_array($name, self::NAMES, true)) {
            $level = $record['level'] ?? null;
            if (!\is_int($level) && !\is_float($level) || $level < self::ERROR) {
                return null;
            }
            $name === '' and $name = 'ERROR';
        }

        /** @var mixed $message */
        $message = $record['message'] ?? '';
        /** @var mixed $channel */
        $channel = $record['channel'] ?? '';
        if (!\is_string($message)) {
            // As JSON, as Buggregator Server shows it
            $json = \json_encode($message, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $message = $json === false ? '' : $json;
        }

        $channel = match (true) {
            // A number goes into the line as written
            \is_string($channel), \is_int($channel), \is_float($channel) => $channel,
            \is_bool($channel) => $channel ? 'true' : 'false',
            default => '',
        };

        return "{$channel}.{$name}: {$message}";
    }
}
