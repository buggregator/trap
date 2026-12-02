<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event;

/**
 * A caught item as the Buggregator UI shows it, made of one or more frames by an {@see EventMapper}.
 *
 * @template TPayload of array|\JsonSerializable
 * @internal
 */
final class Event implements \JsonSerializable
{
    /**
     * Project of the events sent without one. The UI shows only the events of the active project,
     * and it picks the default project when there is nothing else.
     */
    public const DEFAULT_PROJECT = 'default';

    /**
     * @param non-empty-string $uuid
     * @param non-empty-string $type
     * @param TPayload $payload
     * @param \ArrayAccess<non-empty-string, Asset>&\Traversable<non-empty-string, Asset>|null $assets
     * @param array<non-empty-string, list<non-empty-string>> $facets Values the UI filters events by,
     *        see {@see Facets}.
     * @param non-empty-string|null $replaceKey See {@see ReplaceKey}.
     * @param bool $sticky The UI keeps the event on top of its list as it arrives.
     */
    public function __construct(
        public readonly string $uuid,
        public readonly string $type,
        public readonly array|\JsonSerializable $payload,
        public readonly float $timestamp,
        public readonly ?string $project = null,
        public readonly ?\ArrayAccess $assets = null,
        public readonly array $facets = [],
        public readonly ?string $replaceKey = null,
        public readonly bool $sticky = false,
    ) {}

    /**
     * @param non-empty-string $uuid
     *
     * @return self<TPayload>
     */
    public function withUuid(string $uuid): self
    {
        return new self(
            $uuid,
            $this->type,
            $this->payload,
            $this->timestamp,
            $this->project,
            $this->assets,
            $this->facets,
            $this->replaceKey,
            $this->sticky,
        );
    }

    /**
     * @param non-empty-string|null $replaceKey
     *
     * @return self<TPayload>
     */
    public function withReplace(?string $replaceKey, bool $sticky): self
    {
        return new self(
            $this->uuid,
            $this->type,
            $this->payload,
            $this->timestamp,
            $this->project,
            $this->assets,
            $this->facets,
            $replaceKey,
            $sticky,
        );
    }

    /**
     * @return non-empty-string
     */
    public function projectKey(): string
    {
        return $this->project === null || $this->project === '' ? self::DEFAULT_PROJECT : $this->project;
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'uuid' => $this->uuid,
            'type' => $this->type,
            'payload' => $this->payload,
            'timestamp' => $this->timestamp,
            'project' => $this->projectKey(),
        ];
    }
}
