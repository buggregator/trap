<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ToolError;

/**
 * A PCRE pattern an MCP client sends without delimiters.
 *
 * @internal
 */
final class Pattern
{
    /** The delimiter of the pattern: a control character, so that `/` or `~` need no escaping. */
    private const DELIMITER = "\x01";

    /**
     * @param non-empty-string $argument The argument the pattern came in, for the error messages.
     * @param string $flags Modifiers to add, as `i`; `u` is added for a pattern that is valid UTF-8.
     *
     * @return non-empty-string The pattern with delimiters and flags.
     *
     * @throws \InvalidArgumentException When the pattern does not compile.
     */
    public static function compile(string $source, string $argument, string $flags = ''): string
    {
        $pattern = self::DELIMITER . self::escapeDelimiter($source, $argument) . self::DELIMITER . $flags
            . (\mb_check_encoding($source, 'UTF-8') ? 'u' : '');
        $error = null;
        \set_error_handler(static function (int $code, string $message) use (&$error): bool {
            $error = (string) \preg_replace('/^preg_match\(\): /', '', $message);
            return true;
        });
        try {
            $valid = \preg_match($pattern, '') !== false;
        } finally {
            \restore_error_handler();
        }

        $valid or throw new \InvalidArgumentException(\sprintf(
            '`%s` is not a valid regular expression: %s.',
            $argument,
            $error ?? \preg_last_error_msg(),
        ));

        return $pattern;
    }

    /**
     * @param non-empty-string $pattern From {@see self::compile()}.
     * @param non-empty-string $argument
     *
     * @throws ToolError When the pattern hits a PCRE limit, as with nested quantifiers.
     */
    public static function matches(string $pattern, string $text, string $argument): bool
    {
        $result = \preg_match($pattern, $text);
        // A UTF-8 pattern fails on a text that is not UTF-8: its valid parts are searched
        $result === false && \preg_last_error() === \PREG_BAD_UTF8_ERROR
            and $result = \preg_match($pattern, \mb_scrub($text, 'UTF-8'));

        $result !== false or throw self::failed($argument);

        return $result === 1;
    }

    /**
     * @param non-empty-string $pattern From {@see self::compile()}.
     * @param non-empty-string $argument
     *
     * @return list<string> The whole matches, in order.
     *
     * @throws ToolError When the pattern hits a PCRE limit.
     */
    public static function matchAll(string $pattern, string $text, string $argument): array
    {
        $result = \preg_match_all($pattern, $text, $matches);
        $result === false && \preg_last_error() === \PREG_BAD_UTF8_ERROR
            and $result = \preg_match_all($pattern, \mb_scrub($text, 'UTF-8'), $matches);

        $result !== false or throw self::failed($argument);

        return $matches[0];
    }

    /**
     * Escapes the delimiter where the pattern has it, and rejects a trailing backslash, which would escape the
     * closing delimiter: PCRE would report either as an error of a delimiter the client has never written.
     *
     * @throws \InvalidArgumentException
     */
    private static function escapeDelimiter(string $source, string $argument): string
    {
        $trailing = \strlen($source) - \strlen(\rtrim($source, '\\'));
        $trailing % 2 === 0 or throw new \InvalidArgumentException(
            "`$argument` is not a valid regular expression: \\ at end of pattern.",
        );

        // An escape pair is kept as is: its second character is escaped already
        return (string) \preg_replace_callback(
            '/\\\\.|' . self::DELIMITER . '/s',
            static fn(array $match): string => $match[0] === self::DELIMITER ? '\\' . self::DELIMITER : $match[0],
            $source,
        );
    }

    private static function failed(string $argument): ToolError
    {
        return ToolError::limitExceeded(\sprintf(
            'The regular expression in `%s` failed: %s. Simplify it, as by avoiding nested quantifiers.',
            $argument,
            \preg_last_error_msg(),
        ));
    }
}
