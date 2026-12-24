<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mailer\Mcp;

use Buggregator\Trap\Module\Mailer\Mcp\MailText;
use Buggregator\Trap\Module\Mcp\Tool\Pattern;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(MailText::class)]
#[Test]
final class MailTextTest
{
    public function testTakesLinksOfHtmlWithTheirTextThenOfPlainText(): void
    {
        $mail = new MailText(
            "Confirm: https://shop.test/confirm?t=1&u=2\nOr open https://shop.test/help.",
            '<p>Hi!</p><a class="btn" href="https://shop.test/confirm?t=1&amp;u=2"><b>Confirm</b>  your
                address</a> <a href=\'mailto:help@shop.test\'>Mail us</a> <A HREF=https://shop.test/x>X</A>',
        );

        Assert::same($mail->links(), [
            ['url' => 'https://shop.test/confirm?t=1&u=2', 'text' => 'Confirm your address', 'source' => 'html'],
            ['url' => 'mailto:help@shop.test', 'text' => 'Mail us', 'source' => 'html'],
            ['url' => 'https://shop.test/x', 'text' => 'X', 'source' => 'html'],
            ['url' => 'https://shop.test/help', 'source' => 'text'],
        ]);
    }

    public function testLeavesOutLinksAReaderDoesNotSee(): void
    {
        $mail = new MailText('', '<!-- <a href="https://old.test">old</a> --><style>a{}</style>'
            . '<a href="https://new.test"><img src="cid:logo"></a><a href="  ">empty</a>');

        Assert::same($mail->links(), [['url' => 'https://new.test', 'source' => 'html']]);
    }

    #[DataSet(['See https://a.test/x.', 'https://a.test/x'], 'full stop')]
    #[DataSet(['(see https://a.test/x)', 'https://a.test/x'], 'closing bracket')]
    #[DataSet(['https://a.test/wiki/Foo_(bar)', 'https://a.test/wiki/Foo_(bar)'], 'bracket of the URL')]
    #[DataSet(['<https://a.test/x?y=1>,', 'https://a.test/x?y=1'], 'angle brackets')]
    #[DataSet(['[see (https://a.test/x)]', 'https://a.test/x'], 'nested brackets')]
    #[DataSet(["https://a.test/x\u{A0}next", 'https://a.test/x'], 'no-break space')]
    public function testCutsTheSentenceOffAUrlOfPlainText(string $text, string $url): void
    {
        Assert::same((new MailText($text, ''))->links(), [['url' => $url, 'source' => 'text']]);
    }

    public function testReadsTheHrefAttributeOfTheTagOnly(): void
    {
        $mail = new MailText('', '<a title="x href=bad" data-href="worse" href="good">G</a>'
            . '<a title="a>b" href="h2">H2</a><a href="1">one <a href="2">two</a><a name="top">no href</a>');

        Assert::same($mail->links(), [
            ['url' => 'good', 'text' => 'G', 'source' => 'html'],
            ['url' => 'h2', 'text' => 'H2', 'source' => 'html'],
            ['url' => '1', 'text' => 'one', 'source' => 'html'],
            ['url' => '2', 'text' => 'two', 'source' => 'html'],
        ]);
    }

    public function testReadsQuotesOfAttributesAsABrowserDoes(): void
    {
        $mail = new MailText('', '<a title=it\'s href="https://x.test/t">T</a><a href=https://x.test/o\'neil>O</a>'
            . '<!--><a href="https://x.test/v">V</a><!---><img alt="Logo > 2024 edition"><title>Order 10234</title>'
            . '<p>Your code is 482913</p>');

        Assert::same(\array_column($mail->links(), 'url'), [
            'https://x.test/t',
            'https://x.test/o\'neil',
            'https://x.test/v',
        ]);
        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), ['482913']);
    }

    public function testReadsManyUnclosedLinksInLinearTime(): void
    {
        $mail = new MailText('', \implode('', \array_map(static fn(int $i): string => "<a href=\"https://x.test/$i\">link ", \range(1, 40_000))));

        $started = \microtime(true);
        $links = $mail->links();

        Assert::count($links, 40_000);
        Assert::true(\microtime(true) - $started < 5.0, 'Each link scans only up to the next one.');
    }

    public function testReadsAMailOfMegabytes(): void
    {
        $image = '<img src="data:image/png;base64,' . \str_repeat('A', 2_000_000) . '">';
        $mail = new MailText('', '<style>' . \str_repeat('a{}', 700_000) . '</style><a href="https://a.test">'
            . $image . '</a><p>445566</p>');

        Assert::same($mail->links(), [['url' => 'https://a.test', 'source' => 'html']]);
        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), ['445566']);
    }

    public function testFindsCodesInTheVisibleTextOnlyOnce(): void
    {
        $mail = new MailText(
            "Your code is 482913.\nOpen https://shop.test/confirm/77881234",
            '<style>.a{width:123456px}</style><!-- 999999 --><p>Code: <b>482913</b></p><p>Order&nbsp;5521</p>'
                . '<a href="https://shop.test/o/31415926">order</a>',
        );

        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), [
            '482913',
            '5521',
        ]);
    }

    public function testReadsACodeSplitByInlineTagsAsOne(): void
    {
        $mail = new MailText('', '<p>12<b>34</b><span style="color:red">56</span></p><td>7788</td><td>9900</td>'
            . '<!-- 1111 --!>2222 -->');

        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), [
            '123456',
            '7788',
            '9900',
            '2222',
        ]);
    }

    public function testTakesNoCodeFromALinkGluedToAWord(): void
    {
        $mail = new MailText('', 'Visit<a href="https://x.test/v/123456">https://x.test/v/123456</a><b>4321</b>');

        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), ['4321']);
    }

    public function testFindsACodeAfterAUrlAndANoBreakSpace(): void
    {
        $mail = new MailText("https://a.test/x\u{A0}123456", '');

        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), ['123456']);
    }

    public function testFindsCodesOfAnotherPattern(): void
    {
        $mail = new MailText('Use AB12CD or ZZ99YY', '');

        Assert::same($mail->codes(Pattern::compile('[A-Z]{2}\d{2}[A-Z]{2}', 'code_pattern'), 'code_pattern'), [
            'AB12CD',
            'ZZ99YY',
        ]);
    }

    public function testReadsAMailThatIsNotUtf8(): void
    {
        $mail = new MailText("Code \xE9 123456 https://a.test/\xE9x", '');

        Assert::same($mail->codes(Pattern::compile(MailText::CODE_PATTERN, 'code_pattern'), 'code_pattern'), ['123456']);
        Assert::count($mail->links(), 1);
    }
}
