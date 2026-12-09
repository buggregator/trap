<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Frame;

use Buggregator\Trap\Module\Profiler\Frame\Type as PayloadType;
use Buggregator\Trap\Module\Profiler\Struct\Metric;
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
    public const SAMPLES = 'samples';

    /** Calls SPX saw at its sampling ticks: a call that stays on the stack across ticks counts once. */
    public const SAMPLED_CALLS = 'sampled calls';

    /** Nanoseconds in a unit of a pprof sampling period. */
    private const PPROF_PERIOD_UNITS = [
        'nanoseconds' => 1.0,
        'ns' => 1.0,
        'microseconds' => 1e3,
        'us' => 1e3,
        'milliseconds' => 1e6,
        'ms' => 1e6,
        'seconds' => 1e9,
        's' => 1e9,
    ];

    /**
     * Metadata of a profile the Sentry SDK sampled that the web UI reads: `source` labels the profile as Sentry's.
     * So only the {@see PayloadType::Sentry} type sends it, whatever the metadata a client sent with another one.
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
     * @param array<non-empty-string, mixed>|null $measured What a profile restored from a frame measures, as the Trap
     *        that sent the frame told it: the frame doesn't carry the metadata it was told by.
     */
    private function __construct(
        public readonly PayloadType $type,
        private readonly \Closure $callsProvider,
        private readonly ?array $measured = null,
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
            self::measuredOf($data),
        );
    }

    public function getProfile(): Profile
    {
        return $this->profile ??= ($this->callsProvider)();
    }

    /**
     * A sampling profiler counts the samples a function is on the stack in, not its calls; a pprof profile may count
     * something else by its sample type, such as the allocated objects of a heap profile.
     *
     * @return non-empty-string|null The sample type, {@see self::SAMPLES} for the samples,
     *         {@see self::SAMPLED_CALLS} for SPX in sampling mode, null for the calls.
     */
    public function countType(): ?string
    {
        if ($this->measured !== null) {
            /** @var non-empty-string|null $type */
            $type = $this->measured['count_type'] ?? null;

            return $type ?? (isset($this->measured['sampled']) ? self::SAMPLES : null);
        }

        $metadata = $this->getProfile()->metadata;
        if ($this->type === PayloadType::Pprof) {
            /** @var mixed $type */
            $type = $metadata['count_type'] ?? null;

            return \is_string($type) && $type !== '' && \preg_match('/samples?$/i', $type) !== 1 ? $type : self::SAMPLES;
        }

        return match ($this->type) {
            PayloadType::Speedscope => ($metadata['profile_type'] ?? null) === 'sampled' ? self::SAMPLES : null,
            PayloadType::SPX => isset($metadata['sampling_period']) ? self::SAMPLED_CALLS : null,
            PayloadType::Phpspy, PayloadType::Collapsed, PayloadType::Sentry => self::SAMPLES,
            default => null,
        };
    }

    /**
     * @return array<non-empty-string, mixed> The type and {@see ProfileData}, what the profile measures
     *         ({@see self::measures()}), and the {@see self::SENTRY_KEYS} of a Sentry profile.
     */
    public function toArray(): array
    {
        $profile = $this->getProfile();
        $sentry = $this->type === PayloadType::Sentry ? \array_intersect_key($profile->metadata, self::SENTRY_KEYS) : [];

        return ['type' => $this->type->value] + $profile->jsonSerialize() + $sentry + ($this->measured ?? $this->measures());
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * The fields of {@see self::measures()} in the data of a frame, in their order; null when there are none,
     * as from a Trap of a version without them.
     *
     * @return array<non-empty-string, mixed>|null
     */
    private static function measuredOf(array $data): ?array
    {
        $measured = [];
        /** @var mixed $metrics */
        $metrics = $data['metrics'] ?? null;
        if (\is_array($metrics)) {
            $metrics = \array_values(\array_filter(
                $metrics,
                static fn(mixed $metric): bool => \in_array($metric, ['wt', 'cpu', 'mu', 'pmu'], true),
            ));
            $metrics === [] or $measured['metrics'] = $metrics;
        }

        /** @var mixed $countType */
        $countType = $data['count_type'] ?? null;
        \is_string($countType) && $countType !== '' and $measured['count_type'] = $countType;
        ($data['sampled'] ?? null) === true and $measured['sampled'] = true;
        foreach (['samples', 'period_ns'] as $key) {
            /** @var mixed $value */
            $value = $data[$key] ?? null;
            \is_int($value) && $value > 0 and $measured[$key] = $value;
        }

        return $measured === [] ? null : $measured;
    }

    /**
     * What the profile measures, for the web UI: `metrics`, the measured ones of `wt`, `cpu`, `mu` and `pmu`;
     * `sampled` when `ct` counts samples, with their number in `samples` and the sampling period in `period_ns`
     * when known; `count_type` when `ct` counts neither calls nor samples.
     *
     * @return array<non-empty-string, mixed>
     */
    private function measures(): array
    {
        $profile = $this->getProfile();
        $measures = [];

        $metrics = [];
        foreach (Metric::measured($profile->peaks) as $metric) {
            $metric === Metric::Count or $metrics[] = $metric->value;
        }
        $metrics === [] or $measures['metrics'] = $metrics;

        $countType = $this->countType();
        if ($countType !== self::SAMPLES) {
            $countType === null or $measures['count_type'] = $countType;
            return $measures;
        }

        $measures['sampled'] = true;
        // The root sums the samples; a pprof profile without a count column counts its sample records, not samples
        $counted = $this->type !== PayloadType::Pprof || isset($profile->metadata['count_type']);
        $counted && $profile->peaks->ct > 0 and $measures['samples'] = $profile->peaks->ct;
        $period = $this->periodNs();
        $period === null or $measures['period_ns'] = $period;

        return $measures;
    }

    /**
     * The sampling period in nanoseconds: the `period` the readers keep is in seconds, a pprof one in the unit
     * of its `period_type`, which a heap profile gives in bytes.
     *
     * @return positive-int|null
     */
    private function periodNs(): ?int
    {
        $metadata = $this->getProfile()->metadata;
        /** @var mixed $period */
        $period = $metadata['period'] ?? null;
        if (!\is_int($period) && !\is_float($period) || !\is_finite((float) $period) || $period <= 0) {
            return null;
        }

        if ($this->type === PayloadType::Pprof) {
            /** @var mixed $periodType */
            $periodType = $metadata['period_type'] ?? null;
            $parts = \is_string($periodType) ? \explode('/', $periodType) : [];
            $scale = self::PPROF_PERIOD_UNITS[\end($parts)] ?? null;
        } else {
            $scale = 1e9;
        }

        $ns = $scale === null ? 0.0 : \round((float) $period * $scale);
        return $ns >= 1 && $ns < \PHP_INT_MAX ? \max(1, (int) $ns) : null;
    }
}
