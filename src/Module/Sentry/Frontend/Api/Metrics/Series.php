<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Server\Telemetry\Metric;
use Buggregator\Trap\Server\Telemetry\Source;

/**
 * Which points of a metric belong together: one attribute set of one process. A running total can only be
 * compared with the same series before.
 *
 * @internal
 */
final class Series
{
    /**
     * The attributes the OTLP mapper adds to a point. Others that start with `otel.` are the sender's own.
     */
    private const OTLP_POINT_KEYS = [
        'otel.temporality' => true, 'otel.resource' => true, 'otel.scope' => true, 'otel.value' => true,
        'otel.count' => true, 'otel.sum' => true, 'otel.min' => true, 'otel.max' => true,
        'otel.bucket_bounds' => true, 'otel.bucket_counts' => true, 'otel.quantiles' => true,
        'otel.scale' => true, 'otel.zero_count' => true, 'otel.positive' => true, 'otel.negative' => true,
    ];

    /**
     * @param array<array-key, mixed> $attributes Plain values, without the keys the OTLP mapper adds.
     * @param ''|'delta'|'cumulative' $temporality
     * @param string $id Equal for equal series.
     * @param string $process The resource: one process.
     */
    private function __construct(
        public readonly array $attributes,
        public readonly string $temporality,
        public readonly bool $buckets,
        public readonly string $id,
        public readonly string $process,
    ) {}

    public static function of(Metric $metric): self
    {
        $otel = $metric->source === Source::Otel;
        $attributes = [];
        /** @var mixed $value */
        foreach ($metric->attributes as $key => $value) {
            if ($otel && isset(self::OTLP_POINT_KEYS[$key])) {
                continue;
            }
            // A Sentry attribute is typed: `{"type": ..., "value": ...}`
            if (!$otel && \is_array($value) && \array_key_exists('type', $value)) {
                /** @var mixed $value */
                $value = $value['value'] ?? null;
            }
            /** @psalm-suppress MixedAssignment */
            $attributes[$key] = $value;
        }

        /** @var mixed $temporality */
        $temporality = $otel ? $metric->attributes['otel.temporality'] ?? '' : '';
        $temporality = $temporality === 'delta' || $temporality === 'cumulative' ? $temporality : '';
        $buckets = $otel && (isset($metric->attributes['otel.bucket_bounds']) || isset($metric->attributes['otel.scale']));
        /** @var mixed $resource */
        $resource = $otel ? $metric->attributes['otel.resource'] ?? null : null;
        /** @var mixed $scope */
        $scope = $otel ? $metric->attributes['otel.scope'] ?? null : null;

        return new self(
            $attributes,
            $temporality,
            $buckets,
            self::canonical([$attributes, $resource, $scope, $temporality, $buckets]),
            self::canonical($resource),
        );
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->attributes);
    }

    /**
     * An attribute as text; empty when the series does not have it.
     */
    public function label(string $key): string
    {
        /** @var mixed $value */
        $value = $this->attributes[$key] ?? null;

        return match (true) {
            $value === null => '',
            \is_string($value) => $value,
            default => self::canonical($value),
        };
    }

    /**
     * JSON with the keys of every object sorted: equal for equal values.
     */
    private static function canonical(mixed $value): string
    {
        return (string) \json_encode(self::sorted($value), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        $value = \array_map(self::sorted(...), $value);
        \array_is_list($value) or \ksort($value, \SORT_STRING);

        return $value;
    }
}
