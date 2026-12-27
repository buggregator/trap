<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Support\Match\TextMatch;

/**
 * The `search` and `regex` arguments of the tools: words that must all occur, in any order, as parts of words too,
 * and in any case of the Latin letters, with `"quoted text"` one phrase; or a PCRE pattern without delimiters.
 *
 * @internal
 */
final class TextSearch
{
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
     * @return TextMatch|null Null without `search`.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArguments(array $arguments): ?TextMatch
    {
        /** @var mixed $search */
        $search = $arguments['search'] ?? null;
        $regex = Arguments::boolean($arguments, 'regex');
        if ($search === null) {
            $regex and throw new \InvalidArgumentException('`regex` needs `search`, the pattern to match.');
            return null;
        }

        \is_string($search) && $search !== '' or throw new \InvalidArgumentException('`search` must be a non-empty string.');

        return $regex ? TextMatch::regex($search, 'search') : TextMatch::words($search, 'search');
    }
}
