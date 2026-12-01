<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Proto;

/**
 * A concrete frame declares its wire type as `public const TYPE` and passes it to this constructor.
 *
 * @internal
 * @psalm-internal Buggregator
 */
abstract class Frame implements \Stringable, \JsonSerializable
{
    /** @var non-empty-string|null */
    private ?string $replaceKey = null;

    private bool $sticky = false;

    /**
     * @param non-empty-string $type
     */
    public function __construct(
        public readonly string $type,
        public readonly \DateTimeImmutable $time = new \DateTimeImmutable(),
    ) {}

    abstract public static function fromString(string $payload, \DateTimeImmutable $time): static;

    /**
     * @return non-empty-string|null The replace key the frame came with, as an HTTP or mail header;
     *         see {@see \Buggregator\Trap\Server\Event\ReplaceKey}. Not sent on by a sender.
     */
    public function replaceKey(): ?string
    {
        return $this->replaceKey;
    }

    /**
     * Whether the frame came marked to keep its event on top of the UI list.
     */
    public function isSticky(): bool
    {
        return $this->sticky;
    }

    /**
     * @param non-empty-string|null $key
     */
    public function withReplaceKey(?string $key): static
    {
        $frame = clone $this;
        $frame->replaceKey = $key;

        return $frame;
    }

    public function withSticky(bool $sticky): static
    {
        $frame = clone $this;
        $frame->sticky = $sticky;

        return $frame;
    }

    /**
     * @return int<0, max>
     */
    public function getSize(): int
    {
        return \strlen((string) $this);
    }

    #[\Override]
    final public function jsonSerialize(): array
    {
        return [
            'time' => $this->time->format('Y-m-d H:i:s.u'),
            'type' => $this->type,
            'data' => \base64_encode($this->__toString()),
        ];
    }
}
