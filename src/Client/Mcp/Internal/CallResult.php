<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

/**
 * What the server answered to a successful tool call. A result with `isError: true` is thrown instead.
 *
 * @internal The result of {@see \Buggregator\Trap\Client\Mcp::call()}.
 */
final class CallResult
{
    /**
     * @internal Built by the client.
     *
     * @param list<array<array-key, mixed>> $content The content items, as sent.
     * @param array<array-key, mixed>|null $structured The `structuredContent`; null when the tool sent none.
     * @param array<array-key, mixed> $meta The `_meta`.
     */
    public function __construct(
        public readonly array $content,
        public readonly ?array $structured,
        public readonly array $meta,
    ) {}

    /**
     * The text items of the content, joined by line breaks.
     */
    public function text(): string
    {
        $texts = [];
        foreach ($this->content as $item) {
            /** @var mixed $text */
            $text = $item['text'] ?? null;
            ($item['type'] ?? null) === 'text' && \is_string($text) and $texts[] = $text;
        }

        return \implode("\n", $texts);
    }
}
