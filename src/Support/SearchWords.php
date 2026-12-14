<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support;

/**
 * The words of a search, as the web UI and the MCP tools read them: every word must occur, in any order, as a part
 * of a word too; text in double quotes is one phrase. Case is ignored for Latin letters only.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class SearchWords
{
    /**
     * The words of a search in ASCII lower case; text in double quotes stays one phrase, and an unclosed quote
     * runs to the end. Words part at any Unicode space, as the UI splits them.
     *
     * @return list<non-empty-string>
     */
    public static function parse(string $search): array
    {
        // The spaces of JavaScript's \s; ASCII ones only in a search that isn't UTF-8
        [$space, $u] = \preg_match('//u', $search) === 1
            ? ['[\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]', 'u']
            : ['[\t\n\x0B\f\r ]', ''];
        $terms = [];
        foreach (\explode('"', \strtolower($search)) as $i => $part) {
            if ($i % 2 === 1) {
                // Past the backtrack limit, as with a megabyte of spaces, the ASCII ones go
                $phrase = \preg_replace("/^$space+|$space+$/$u", '', $part) ?? \trim($part);
                $phrase === '' or $terms[] = $phrase;
                continue;
            }

            $words = \preg_split("/$space+/$u", $part, flags: \PREG_SPLIT_NO_EMPTY);
            $words === false or \array_push($terms, ...$words);
        }

        /** @var list<non-empty-string> $terms */
        return $terms;
    }
}
