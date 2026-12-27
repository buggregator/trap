<?php

declare(strict_types=1);

namespace Buggregator\Trap\Support\Match;

use Buggregator\Trap\Support\SearchWords;

/**
 * A search of texts: words that must all occur, in any order, as parts of words too, and in any case of the Latin
 * letters, with `"quoted text"` one phrase; or a PCRE pattern.
 *
 * @internal
 */
final class TextMatch
{
    /**
     * @param list<non-empty-string> $words Words and phrases, for a search by words.
     * @param non-empty-string|null $regex The pattern with delimiters and flags; null for a search by words.
     * @param non-empty-string $argument The argument the pattern came in, for the error of a PCRE limit.
     */
    private function __construct(
        private readonly array $words,
        private readonly ?string $regex,
        private readonly string $argument,
    ) {}

    /**
     * @param non-empty-string $argument The argument the words came in, for the error messages.
     *
     * @throws \InvalidArgumentException For a text of no word: left out, it would widen the search.
     */
    public static function words(string $search, string $argument): self
    {
        $words = SearchWords::parse($search);
        $words === [] and throw new \InvalidArgumentException(
            "`{$argument}` holds no words: leave it out to take any text.",
        );

        return new self($words, null, $argument);
    }

    /**
     * A pattern without delimiters, matched in any case.
     *
     * @param non-empty-string $argument The argument the pattern came in, for the error messages.
     *
     * @throws \InvalidArgumentException When the pattern does not compile.
     */
    public static function regex(string $source, string $argument): self
    {
        return new self([], Pattern::compile($source, $argument, 'i'), $argument);
    }

    /**
     * Whether the texts together match: each word occurs in any of them, or the pattern matches one.
     *
     * @param string|\Closure(): string ...$texts A closure for a text that costs to get: it is called only when
     *        the texts before it do not match.
     *
     * @throws PatternFailed When the regular expression hits a PCRE limit, as with nested quantifiers.
     */
    public function matches(string|\Closure ...$texts): bool
    {
        $words = $this->words;
        foreach ($texts as $text) {
            \is_string($text) or $text = $text();
            if ($this->regex !== null) {
                if (Pattern::matches($this->regex, $text, $this->argument)) {
                    return true;
                }

                continue;
            }

            // Byte-wise: `stripos()` ignores the case of the ASCII letters only, as the words are lowered
            $words = \array_filter($words, static fn(string $word): bool => \stripos($text, $word) === false);
            if ($words === []) {
                return true;
            }
        }

        return false;
    }
}
