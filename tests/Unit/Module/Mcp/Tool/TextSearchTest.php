<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Tool\TextSearch;
use Buggregator\Trap\Support\Match\Pattern;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(TextSearch::class)]
#[Covers(TextMatch::class)]
#[Covers(Pattern::class)]
final class TextSearchTest
{
    public function testSchema(): void
    {
        $schema = TextSearch::schema('events');

        Assert::same(\array_keys($schema), ['search', 'regex']);
        Assert::same($schema['search']['type'], 'string');
        Assert::same($schema['search']['minLength'], 1);
        Assert::same($schema['search']['description'], 'Only the events that hold all these words, in any order, as parts of words too, and in any case of the Latin letters; `"quoted text"` is one phrase.');
        Assert::same($schema['regex']['type'], 'boolean');
        Assert::false($schema['regex']['default']);
    }

    public function testNoSearch(): void
    {
        Assert::null(TextSearch::fromArguments([]));
        Assert::null(TextSearch::fromArguments(['regex' => false]));
    }

    #[DataSet(['order_id', '"ORDER_ID" => 42', true], 'any case')]
    #[DataSet(['pay decl', 'Payment declined', true], 'parts of words')]
    #[DataSet(['declined payment', 'Payment declined', true], 'any order')]
    #[DataSet(['payment refunded', 'Payment declined', false], 'every word')]
    #[DataSet(['"payment declined"', 'PAYMENT DECLINED', true], 'phrase')]
    #[DataSet(['"declined payment"', 'Payment declined', false], 'phrase in its order')]
    #[DataSet(['"payment  decl', 'payment  declined', true], 'unclosed quote runs to the end')]
    #[DataSet(['заказ', 'новый заказ', true], 'other letters as written')]
    #[DataSet(['Заказ', 'новый заказ', false], 'case of other letters counts')]
    #[DataSet(['order_id', 'order-id', false], 'absent')]
    #[DataSet(['a.c', 'abc', false], 'regex characters are literal')]
    public function testWords(string $search, string $text, bool $expected): void
    {
        Assert::same(TextSearch::fromArguments(['search' => $search])?->matches($text), $expected);
    }

    public function testWordsMayBeInDifferentTexts(): void
    {
        $search = TextSearch::fromArguments(['search' => 'payment card']);

        Assert::true($search?->matches('Payment declined', 'card 4242'));
        Assert::false($search?->matches('Payment declined', 'no such word'));
    }

    public function testPatternMayMatchALaterText(): void
    {
        $search = TextSearch::fromArguments(['search' => 'card\s+declined', 'regex' => true]);

        Assert::true($search?->matches('Payment', 'card declined'));
        Assert::false($search?->matches('Payment', 'card accepted'));
    }

    public function testLaterTextIsReadOnlyWhenNeeded(): void
    {
        $search = TextSearch::fromArguments(['search' => 'payment']);
        $read = false;

        $matched = $search?->matches('Payment declined', static function () use (&$read): string {
            $read = true;
            return '';
        });

        Assert::true($matched);
        Assert::false($read);
    }

    #[DataSet([' '], 'spaces')]
    #[DataSet(['""'], 'empty phrase')]
    public function testSearchOfNoWordsFails(string $search): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('`search` holds no words: leave it out to take any text.');

        TextSearch::fromArguments(['search' => $search]);
    }

    #[DataSet(['order_id\W+\d+', '"ORDER_ID" => 42', true], 'pattern in any case')]
    #[DataSet(['^b$', "a\nb", false], 'anchors take the whole text')]
    #[DataSet(['a/b~c', 'a/b~c', true], 'slash and tilde need no escaping')]
    #[DataSet(['^\d+$', '42', true], 'digits')]
    public function testRegex(string $search, string $text, bool $expected): void
    {
        Assert::same(TextSearch::fromArguments(['search' => $search, 'regex' => true])?->matches($text), $expected);
    }

    #[DataSet(['x', "x\xFF", true], 'ASCII')]
    #[DataSet(['заказ', "\xFFНовый заказ", true], 'other letters')]
    #[DataSet(['y', "x\xFF", false], 'absent')]
    public function testTextNotInUtf8IsSearchedAsByWords(string $search, string $text, bool $expected): void
    {
        $regex = TextSearch::fromArguments(['search' => $search, 'regex' => true]);
        $substring = TextSearch::fromArguments(['search' => $search]);

        Assert::same($regex?->matches($text), $expected);
        Assert::same($substring?->matches($text), $expected);
    }

    #[DataSet(["a\x01b", "a\x01b", true], 'delimiter')]
    #[DataSet(["a\\\x01b", "a\x01b", true], 'escaped delimiter')]
    #[DataSet(['a\\\\', 'a\\', true], 'escaped backslash at the end')]
    #[DataSet(["[\x01]", "\x01", true], 'delimiter in a class')]
    public function testDelimiterNeedsNoEscaping(string $search, string $text, bool $expected): void
    {
        Assert::same(TextSearch::fromArguments(['search' => $search, 'regex' => true])?->matches($text), $expected);
    }

    #[DataSet(['abc\\'], 'one')]
    #[DataSet(['abc\\\\\\'], 'three')]
    public function testTrailingBackslashIsRejected(string $search): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('`search` is not a valid regular expression: \ at end of pattern.');

        TextSearch::fromArguments(['search' => $search, 'regex' => true]);
    }

    public function testInvalidRegexIsRejected(): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessageMatchingRegex('/^`search` is not a valid regular expression: .*missing closing parenthesis/');

        TextSearch::fromArguments(['search' => '(unclosed', 'regex' => true]);
    }

    public function testCatastrophicRegexFailsTheCall(): void
    {
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        // Without JIT the limit is of backtracking: the error is the same on every platform
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');
        $search = TextSearch::fromArguments(['search' => '(a+)+$', 'regex' => true]);

        try {
            $search?->matches(\str_repeat('a', 40) . 'b');
            Assert::fail('The match must fail.');
        } catch (PatternFailed $e) {
            Assert::same(ErrorKind::of($e), ErrorKind::LimitExceeded);
            Assert::same($e->getMessage(), 'The regular expression in `search` failed: Backtrack limit exhausted. Simplify it, as by avoiding nested quantifiers.');
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }
    }

    #[DataSet([['search' => ''], '`search` must be a non-empty string.'], 'empty search')]
    #[DataSet([['search' => 1], '`search` must be a non-empty string.'], 'number')]
    #[DataSet([['search' => 'a', 'regex' => 'yes'], '`regex` must be a boolean.'], 'regex not boolean')]
    #[DataSet([['regex' => true], '`regex` needs `search`, the pattern to match.'], 'regex without search')]
    public function testInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        TextSearch::fromArguments($arguments);
    }
}
