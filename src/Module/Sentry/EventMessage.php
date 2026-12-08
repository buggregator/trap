<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry;

/**
 * The message of a Sentry event. SDKs send it as `logentry` (Python), as a `message` object with the template,
 * its params and the `formatted` text (PHP `captureMessage()` with params), or as a plain `message` string.
 *
 * @internal
 */
final class EventMessage
{
    /**
     * The first of `logentry.formatted`, `message` (a string or its `formatted`), `logentry.message`,
     * `message.message`; null without any of them.
     */
    public static function of(array $event): mixed
    {
        /** @var mixed $candidate */
        foreach (self::candidates($event) as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The text of {@see self::of()} for the console: a scalar as a string, anything else as no text.
     */
    public static function text(array $event): string
    {
        /** @var mixed $message */
        $message = self::of($event);

        return \is_scalar($message) ? \trim((string) $message) : '';
    }

    /**
     * @return list<mixed>
     */
    private static function candidates(array $event): array
    {
        /** @var mixed $logentry */
        $logentry = $event['logentry'] ?? null;
        /** @var mixed $message */
        $message = $event['message'] ?? null;

        return [
            \is_array($logentry) ? $logentry['formatted'] ?? null : null,
            \is_array($message) ? $message['formatted'] ?? null : $message,
            \is_array($logentry) ? $logentry['message'] ?? null : $logentry,
            \is_array($message) ? $message['message'] ?? null : null,
        ];
    }
}
