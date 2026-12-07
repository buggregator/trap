<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\HttpDump\Frontend;

use Buggregator\Trap\Server\Event\Previewable;
use Buggregator\Trap\Server\Event\Searchable;

/**
 * The `http-dump` payload: `{"received_at", "host", "request"}`, with the body of the request in `request.body`,
 * its size in `request.body_size`, and `request.body_truncated` when the body holds only its start. A parsed form
 * leaves the body empty and puts its fields in `request.post`, with `request.post_truncated` when they are cut;
 * `request.files_truncated` marks a list of uploaded files that is cut.
 *
 * The feed gets the body, and the form fields, up to {@see CARD_BODY_SIZE} bytes, for the card's size and its cURL
 * copy: the lists of events are encoded whole, and a body of each would make one of them hundreds of megabytes.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\HttpDump
 */
final class Payload implements Previewable, Searchable
{
    /** Bytes of the body the feed gets */
    public const CARD_BODY_SIZE = 32 * 1024;

    /**
     * Form fields kept, nested ones included: PHP's default `max_input_vars`. A field costs PHP far more memory
     * than its bytes, so a budget of bytes alone would let a form of empty fields take megabytes.
     */
    public const MAX_FIELDS = 1000;

    /**
     * @param array{
     *     received_at: string,
     *     host: string,
     *     request: array{
     *         body: string,
     *         body_size: int<0, max>,
     *         body_truncated: bool,
     *         post: array<array-key, mixed>,
     *         post_truncated: bool,
     *         ...<string, mixed>
     *     },
     * } $data
     */
    public function __construct(
        public readonly array $data,
    ) {}

    /**
     * Keep form fields, in their order, within a budget for the bytes of their names and values together and
     * within {@see MAX_FIELDS}: the value at the budget keeps its start, the fields past either limit are dropped.
     *
     * @param array<array-key, mixed> $fields
     * @param int<0, max> $budget
     *
     * @return array{array<array-key, mixed>, bool} The fields and whether any of them was cut or dropped.
     */
    public static function cutFields(array $fields, int $budget): array
    {
        $cut = false;
        $count = self::MAX_FIELDS;
        $fields = self::cut($fields, $budget, $count, $cut);

        return [$fields, $cut];
    }

    /**
     * The start of a text in at most `$length` bytes, without the part of a UTF-8 character the cut would split.
     *
     * Not `mb_strcut()`: on a run of bytes that only continue a character it backs up to the start of the text.
     *
     * @param int<0, max> $length
     */
    public static function cutText(string $text, int $length): string
    {
        if (\strlen($text) <= $length) {
            return $text;
        }

        // The lead byte of the character the cut splits is at most 3 bytes back; past it the bytes aren't UTF-8
        for ($start = $length; $start > \max(0, $length - 3) && (\ord($text[$start]) & 0xC0) === 0x80; --$start);
        $lead = \ord($text[$start]);
        // C0, C1 and F5-FF never lead a UTF-8 character
        $size = match (true) {
            $lead >= 0xC2 && $lead <= 0xDF => 2,
            $lead >= 0xE0 && $lead <= 0xEF => 3,
            $lead >= 0xF0 && $lead <= 0xF4 => 4,
            default => 1,
        };

        return \substr($text, 0, $start < $length && $start + $size > $length ? $start : $length);
    }

    #[\Override]
    public function preview(): array
    {
        $data = $this->data;
        $body = $data['request']['body'];
        if (\strlen($body) > self::CARD_BODY_SIZE) {
            $data['request']['body'] = self::cutText($body, self::CARD_BODY_SIZE);
            $data['request']['body_truncated'] = true;
        }

        [$post, $cut] = self::cutFields($data['request']['post'], self::CARD_BODY_SIZE);
        if ($cut) {
            $data['request']['post'] = $post;
            $data['request']['post_truncated'] = true;
        }

        return $data;
    }

    /**
     * The search reads none of the fields of a request.
     */
    #[\Override]
    public function searchText(): string
    {
        return '';
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->data;
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array<array-key, mixed>
     */
    private static function cut(array $fields, int &$budget, int &$count, bool &$cut): array
    {
        $result = [];
        /** @var mixed $value */
        foreach ($fields as $name => $value) {
            $budget -= \strlen((string) $name);
            if ($budget < 0 || --$count < 0) {
                $cut = true;
                break;
            }

            if (\is_array($value)) {
                $result[$name] = self::cut($value, $budget, $count, $cut);
            } elseif (\is_string($value)) {
                if (\strlen($value) > $budget) {
                    $value = self::cutText($value, $budget);
                    $cut = true;
                }
                $budget -= \strlen($value);
                $result[$name] = $value;
            } else {
                /** @psalm-suppress MixedAssignment A form holds only strings and arrays; anything else is copied */
                $result[$name] = $value;
            }
        }

        return $result;
    }
}
