<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Support\SearchWords;

/**
 * The `search` and `regex` arguments: words that must all occur, in any order, as parts of words too, and in any
 * case of the Latin letters, with `"quoted text"` one phrase; or a PCRE pattern without delimiters.
 *
 * @internal
 */
final class TextSearch
{
    /**
     * @param list<non-empty-string> $words Words and phrases, for a search by words.
     * @param non-empty-string|null $regex The pattern with delimiters and flags; null for a search by words.
     */
    private function __construct(
        private readonly array $words,
        private readonly ?string $regex,
    ) {}

    /**
     * @return array<non-empty-string, array<non-empty-string, mixed>> Properties of the input schema.
     */
    public static function schema(string $subject): array
    {
        return [
            'search' => [
                'type' => 'string',
                'minLength' => 1,
                'description' => "Only the $subject that hold all these words, in any order, as parts of words "
                    . 'too, and in any case of the Latin letters; `"quoted text"` is one phrase.',
            ],
            'regex' => [
                'type' => 'boolean',
                'default' => false,
                'description' => '`search` is a PCRE regular expression without delimiters, such as '
                    . '`order_id\W+\d+`, matched in any case.',
            ],
        ];
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return self|null Null without `search`.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArguments(array $arguments): ?self
    {
        /** @var mixed $search */
        $search = $arguments['search'] ?? null;
        $regex = Arguments::boolean($arguments, 'regex');
        if ($search === null) {
            $regex and throw new \InvalidArgumentException('`regex` needs `search`, the pattern to match.');
            return null;
        }

        \is_string($search) && $search !== '' or throw new \InvalidArgumentException('`search` must be a non-empty string.');
        if (!$regex) {
            $words = SearchWords::parse($search);
            // Left out, a search of only spaces or quotes would widen the call
            $words === [] and throw new \InvalidArgumentException(
                '`search` holds no words: leave it out to take any text.',
            );

            return new self($words, null);
        }

        return new self([], Pattern::compile($search, 'search', 'i'));
    }

    /**
     * Whether the texts together match: each word occurs in any of them, or the pattern matches one.
     *
     * @param string|\Closure(): string ...$texts A closure for a text that costs to get: it is called only when
     *        the texts before it do not match.
     *
     * @throws ToolError When the regular expression hits a PCRE limit, as with nested quantifiers.
     */
    public function matches(string|\Closure ...$texts): bool
    {
        $words = $this->words;
        foreach ($texts as $text) {
            \is_string($text) or $text = $text();
            if ($this->regex !== null) {
                if (Pattern::matches($this->regex, $text, 'search')) {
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
