<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

/**
 * The opaque cursor of the listing tools: `<stream mark>.<store ID>:<sequence number>`. The mark tells the stream:
 * `e` for events, `t` for traces, `l` for log lines, the same on every server of the MCP contract. The store ID
 * is random per Trap process: {@see self::since()} reads a cursor of an earlier run as no cursor,
 * {@see self::exact()} rejects it. A cursor of another stream fails both.
 *
 * @internal
 */
final class Cursor
{
    public const EVENTS = 'e';
    public const TRACES = 't';
    public const LOGS = 'l';

    /** What a cursor of each stream is returned by, for the message of a cursor passed to another stream. */
    private const STREAMS = [
        self::EVENTS => 'the events, of `events_list`, `events_wait` or `events_clear`',
        self::TRACES => 'the traces, of `traces_list` or `traces_wait`',
        self::LOGS => 'the log lines, of `logs_list` or `logs_wait`',
    ];

    /**
     * @param self::EVENTS|self::TRACES|self::LOGS $stream
     *
     * @return non-empty-string
     */
    public static function encode(string $stream, string $storeId, int $seq): string
    {
        return "$stream.$storeId:$seq";
    }

    /**
     * Reads the `since` argument.
     *
     * @param array<array-key, mixed> $arguments
     * @param self::EVENTS|self::TRACES|self::LOGS $stream
     * @param int<0, max> $last The current sequence number of the store.
     *
     * @return int<0, max> The sequence number; 0, for everything, when the cursor is missing, empty,
     *         malformed, of another Trap process, or ahead of the store.
     *
     * @throws \InvalidArgumentException For a cursor of another stream.
     */
    public static function since(array $arguments, string $stream, string $storeId, int $last): int
    {
        /** @var mixed $since */
        $since = $arguments['since'] ?? '';
        \is_string($since) or throw new \InvalidArgumentException('`since` must be a string.');
        self::checkStream($since, $stream);

        [$id, $seq] = \explode(':', $since, 2) + [1 => ''];
        if ($id !== "$stream.$storeId" || !\ctype_digit($seq)) {
            return 0;
        }

        $seq = (int) $seq;

        return $seq >= 0 && $seq <= $last ? $seq : 0;
    }

    /**
     * Reads a cursor that must be of this store, of this process, and not ahead of it.
     *
     * @param self::EVENTS|self::TRACES|self::LOGS $stream
     * @param int<0, max> $last The current sequence number of the store.
     *
     * @return int<0, max>|null The sequence number; null for any other value.
     *
     * @throws \InvalidArgumentException For a cursor of another stream.
     */
    public static function exact(mixed $since, string $stream, string $storeId, int $last): ?int
    {
        \is_string($since) and self::checkStream($since, $stream);
        if (!\is_string($since) || \preg_match('/^([^:]++):(\d++)$/D', $since, $match) !== 1) {
            return null;
        }

        $seq = (int) $match[2];

        return $match[1] === "$stream.$storeId" && $seq >= 0 && $seq <= $last ? $seq : null;
    }

    /**
     * Read as one of another store, a cursor of another stream would take all the items.
     *
     * @throws \InvalidArgumentException
     */
    private static function checkStream(string $since, string $stream): void
    {
        $mark = \preg_match('/^([a-z])\./', $since, $match) === 1 ? $match[1] : null;
        if ($mark === null || $mark === $stream || !isset(self::STREAMS[$mark])) {
            return;
        }

        throw new \InvalidArgumentException(\sprintf(
            '`since` is a cursor of %s; pass a cursor of %s.',
            self::STREAMS[$mark],
            self::STREAMS[$stream],
        ));
    }
}
