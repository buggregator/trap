<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mailer\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\Pattern;
use Buggregator\Trap\Module\Mcp\ToolError;

/**
 * The links and the codes, such as one-time passwords, of a mail: what a test reads to confirm an address or log in.
 *
 * The HTML is scanned without lazy `.*?` bodies: a style or a link around a `data:` image runs to megabytes, past
 * the backtracking limit of PCRE.
 *
 * @internal
 */
final class MailText
{
    /** One-time codes and confirmation numbers: 4 to 8 digits in a row. */
    public const CODE_PATTERN = '\b\d{4,8}\b';

    /** The start of what a reader of the mail does not see: a style, a script, the title, a comment, a declaration. */
    private const HIDDEN = '/<(?:style|script|title)\b|<!--|<!|<\?xml\b/i';

    /**
     * The attributes of a tag up to its `>`: a quote opens a value only right after `=`, and a `>` inside a quoted
     * value does not end the tag.
     */
    private const TAG_BODY = '(?:[^>"\'=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s>]*+)|["\'])*+>';

    private const ANCHOR = '/<a\b' . self::TAG_BODY . '/i';
    private const TAG = '/<\/?([a-z][a-z0-9]*+)' . self::TAG_BODY . '/i';

    /**
     * Tags inside a line of text: `<b>12</b>34` reads `1234`, where a block tag parts the words. A link parts them
     * too, though a browser glues it: its URL, written out as its text, must stay a URL to be left out of the codes.
     */
    private const INLINE = ['abbr', 'b', 'bdi', 'bdo', 'big', 'cite', 'code', 'del', 'dfn', 'em', 'font', 'i', 'ins',
        'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var'];

    private const ATTRIBUTE = '/([^\s"\'>\/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>]++)))?/';
    private const URL = '/\bhttps?:\/\/[^\s<>"\']++/iu';
    private const SENTENCE_END = '.,;:!?';

    public function __construct(
        private readonly string $text,
        private readonly string $html,
    ) {}

    /**
     * The links of the HTML, with their text, then those of the plain text; each URL once, the first kept.
     *
     * @return list<array{url: string, text?: non-empty-string, source: 'html'|'text'}>
     *
     * @throws ToolError When the HTML is past what PCRE can scan.
     */
    public function links(): array
    {
        $links = [];
        $html = self::visible(self::utf8($this->html));
        \preg_match_all(self::ANCHOR, $html, $tags, \PREG_OFFSET_CAPTURE) !== false or throw self::tooLarge();
        $tags = $tags[0];
        foreach ($tags as $i => [$tag, $start]) {
            $url = \trim(self::decode(self::href($tag) ?? ''));
            if ($url === '' || isset($links[$url])) {
                continue;
            }

            // The text runs to the closing tag, or to the next link when a mail leaves one unclosed
            $from = $start + \strlen($tag);
            $to = $tags[$i + 1][1] ?? \strlen($html);
            $inner = \substr($html, $from, $to - $from);
            \preg_match('/<\/a\s*+>/i', $inner, $close, \PREG_OFFSET_CAPTURE) === 1
                and $inner = \substr($inner, 0, $close[0][1]);
            $text = self::plain($inner);
            $links[$url] = ['url' => $url] + ($text === '' ? [] : ['text' => $text]) + ['source' => 'html'];
        }

        foreach (self::urls(self::utf8($this->text)) as $url) {
            $links[$url] ??= ['url' => $url, 'source' => 'text'];
        }

        return \array_values($links);
    }

    /**
     * The matches of the pattern in the plain text, then in the text the HTML shows; each once. The URLs are left
     * out of both: a number in a link is no code, and {@see self::links()} gives the link.
     *
     * @param non-empty-string $pattern From {@see Pattern::compile()}.
     * @param non-empty-string $argument The argument the pattern came in, for the error message.
     *
     * @return list<string>
     *
     * @throws ToolError When the pattern hits a PCRE limit, or the HTML is past what PCRE can scan.
     */
    public function codes(string $pattern, string $argument): array
    {
        $codes = [];
        foreach ([self::utf8($this->text), self::plain($this->html)] as $text) {
            $text = \preg_replace(self::URL, ' ', $text) ?? throw self::tooLarge();
            foreach (Pattern::matchAll($pattern, $text, $argument) as $code) {
                $code === '' or $codes[$code] = $code;
            }
        }

        return \array_values($codes);
    }

    /**
     * The value of the `href` attribute of an opening tag, entities not decoded; null without one.
     */
    private static function href(string $tag): ?string
    {
        \preg_match_all(self::ATTRIBUTE, \substr($tag, 2, -1), $attributes, \PREG_SET_ORDER);
        foreach ($attributes as $attribute) {
            if (\strtolower($attribute[1]) === 'href') {
                return ($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? '');
            }
        }

        return null;
    }

    /**
     * URLs written out in a UTF-8 text, without the punctuation that ends the sentence around them.
     *
     * @return list<string>
     */
    private static function urls(string $text): array
    {
        \preg_match_all(self::URL, $text, $matches);
        $urls = [];
        foreach ($matches[0] as $url) {
            // A bracket that closes one the URL did not open belongs to the text: `[see (https://a.test/x)]`
            do {
                $before = $url;
                $url = \rtrim($url, self::SENTENCE_END);
                foreach (['(' => ')', '[' => ']'] as $open => $close) {
                    \str_ends_with($url, $close) && \substr_count($url, $close) > \substr_count($url, $open)
                        and $url = \substr($url, 0, -1);
                }
            } while ($url !== $before);
            \preg_match('/^https?:\/\/./i', $url) === 1 and $urls[] = $url;
        }

        return $urls;
    }

    /**
     * The text a reader sees in a piece of HTML, the spaces collapsed.
     *
     * @throws ToolError
     */
    private static function plain(string $html): string
    {
        $text = \preg_replace_callback(
            self::TAG,
            static fn(array $tag): string => \in_array(\strtolower($tag[1]), self::INLINE, true) ? '' : ' ',
            self::visible(self::utf8($html)),
        ) ?? throw self::tooLarge();
        $text = \preg_replace('/\s++/u', ' ', self::decode($text)) ?? throw self::tooLarge();

        return \trim($text);
    }

    /**
     * The HTML without its styles, scripts, title, comments and declarations; an unclosed one hides the rest.
     */
    private static function visible(string $html): string
    {
        $visible = '';
        $at = 0;
        while (\preg_match(self::HIDDEN, $html, $match, \PREG_OFFSET_CAPTURE, $at) === 1) {
            [$open, $start] = $match[0];
            $visible .= \substr($html, $at, $start - $at);
            $end = match (\strtolower($open)) {
                '<style' => '</style',
                '<script' => '</script',
                '<title' => '</title',
                '<!--' => '-->',
                default => '>',
            };
            if ($end === '-->') {
                // `<!-->` and `<!--->` are empty comments: their `-->` overlaps the opening; `--!>` ends one too
                if (\preg_match('/--!?>/', $html, $close, \PREG_OFFSET_CAPTURE, $start + 2) !== 1) {
                    return $visible;
                }
                $at = $close[0][1] + \strlen($close[0][0]);
                continue;
            }

            $close = \stripos($html, $end, $start + \strlen($open));
            if ($close === false) {
                return $visible;
            }

            $at = $close + \strlen($end);
            if (\str_starts_with($end, '</')) {
                $tagEnd = \strpos($html, '>', $at);
                $at = $tagEnd === false ? \strlen($html) : $tagEnd + 1;
            }
        }

        return $visible . \substr($html, $at);
    }

    private static function decode(string $html): string
    {
        return \html_entity_decode($html, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }

    private static function utf8(string $text): string
    {
        return \mb_check_encoding($text, 'UTF-8') ? $text : \mb_scrub($text, 'UTF-8');
    }

    private static function tooLarge(): ToolError
    {
        return ToolError::limitExceeded(\sprintf('The mail is too large to read: %s.', \preg_last_error_msg()));
    }
}
