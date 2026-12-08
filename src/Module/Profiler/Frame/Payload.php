<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Frame;

use Buggregator\Trap\Module\Profiler\Frame\Type as PayloadType;
use Buggregator\Trap\Module\Profiler\Struct\Peaks;
use Buggregator\Trap\Module\Profiler\Struct\Profile;

/**
 * @psalm-type Metadata = array{
 *     date: int,
 *     hostname: non-empty-string,
 *     filename?: non-empty-string,
 *     ...
 * }
 *
 * @psalm-type PayloadInput = array{
 *     type: non-empty-string,
 *     date: int,
 *     tags: array<non-empty-string, non-empty-string>,
 *     peaks: PeaksData,
 *     ...
 * }
 *
 * @psalm-import-type ProfileData from Profile
 * @psalm-import-type PeaksData from Peaks
 *
 * @internal
 * @psalm-internal Buggregator
 */
final class Payload implements \JsonSerializable
{
    /**
     * Metadata of a profile the Sentry SDK sampled that the web UI reads: with `sampled`, it hides CPU and memory,
     * names `ct` «Samples» and labels the profile as Sentry's. So only the {@see PayloadType::Sentry} type sends it,
     * whatever the metadata a client sent with another one.
     */
    private const SENTRY_KEYS = [
        'source' => true,
        'sampled' => true,
        'samples' => true,
        'period_ns' => true,
        'trace_id' => true,
        'transaction_id' => true,
        'transaction' => true,
    ];

    private ?Profile $profile = null;

    /**
     * @param \Closure(): Profile $callsProvider
     */
    private function __construct(
        public readonly PayloadType $type,
        private readonly \Closure $callsProvider,
    ) {}

    /**
     * @param \Closure(): Profile $callsProvider
     */
    public static function new(
        PayloadType $type,
        \Closure $callsProvider,
    ): self {
        return new self($type, $callsProvider);
    }

    /**
     * @param PayloadInput $data
     */
    public static function fromArray(array $data, ?PayloadType $type = null): static
    {
        $provider = static fn(): Profile => Profile::fromArray($data);

        $type ??= PayloadType::from($data['type']);

        return new self(
            $type,
            $provider,
        );
    }

    public function getProfile(): Profile
    {
        return $this->profile ??= ($this->callsProvider)();
    }

    /**
     * @return array<non-empty-string, mixed> The type and {@see ProfileData}, and the {@see self::SENTRY_KEYS}
     *         of a Sentry profile.
     */
    public function toArray(): array
    {
        $profile = $this->getProfile();

        return ['type' => $this->type->value] + $profile->jsonSerialize() + ($this->type === PayloadType::Sentry
            ? \array_intersect_key($profile->metadata, self::SENTRY_KEYS)
            : []);
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
