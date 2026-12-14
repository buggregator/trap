<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Telemetry;

/**
 * The one level vocabulary of the log lines of every source, as buggregator/server has it: `trace`, `debug`,
 * `info`, `warn`, `error`, `fatal`.
 *
 * @internal
 */
final class LogLevel
{
    public const LEVELS = ['trace', 'debug', 'info', 'warn', 'error', 'fatal'];

    /** Level names of Monolog and of other loggers that are not in the vocabulary */
    private const NAMES = [
        '' => 'info',
        'warning' => 'warn',
        'notice' => 'info',
        'critical' => 'fatal',
        'alert' => 'fatal',
        'emergency' => 'fatal',
    ];

    /**
     * The level of the vocabulary for a level name as sent: Monolog's `WARNING` is `warn`, `CRITICAL` is `fatal`.
     * A name it doesn't know stays, in lower case.
     */
    public static function of(string $levelName): string
    {
        $lower = \strtolower(\trim($levelName));
        return self::NAMES[$lower] ?? $lower;
    }

    /**
     * An error or a fatal level of the vocabulary: a line of it is one of the errors of its trace.
     */
    public static function isError(string $level): bool
    {
        return $level === 'error' || $level === 'fatal';
    }
}
