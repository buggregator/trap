<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Http\OtlpTrap;

use Buggregator\Trap\Module\Tracing\Frame\OtlpMetrics;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Decodes the OTLP/JSON encoding of `ExportMetricsServiceRequest`. Data points are reduced as
 * {@see OtlpMetrics} describes: a histogram keeps its buckets, a summary its quantiles, and a running total its
 * temporality and start. A bucket list that does not fit its bounds, or a non-finite bound or quantile, is dropped.
 *
 * @internal
 * @psalm-internal Buggregator\Trap\Module\Tracing\Http
 *
 * @psalm-import-type MetricData from OtlpMetrics
 * @psalm-import-type DataPointData from OtlpMetrics
 */
final class JsonMetricsDecoder implements Decoder
{
    public const CONTENT_TYPE = 'application/json';
    private const TYPES = ['gauge', 'sum', 'histogram', 'exponentialHistogram', 'summary'];
    private const MAX_EXEMPLARS = 20;

    /**
     * @param int<1, max> $maxRecords Data points accepted in one request.
     */
    public function __construct(
        public readonly int $maxRecords = self::MAX_RECORDS,
    ) {}

    #[\Override]
    public function decode(string $payload, \DateTimeImmutable $time): OtlpMetrics
    {
        $data = JsonReader::decode($payload);

        $count = 0;
        /** @var mixed $resource */
        foreach (JsonReader::arrayField($data, 'resourceMetrics') as $resource) {
            /** @var mixed $scope */
            foreach (JsonReader::arrayField($resource, 'scopeMetrics') as $scope) {
                /** @var mixed $metric */
                foreach (JsonReader::arrayField($scope, 'metrics') as $metric) {
                    foreach (self::TYPES as $type) {
                        $count += \count(JsonReader::arrayField(JsonReader::arrayField($metric, $type), 'dataPoints'));
                    }
                }
            }
        }
        $count > $this->maxRecords and throw LimitExceededException::records($this->maxRecords, 'data points');

        $result = [];
        /** @var mixed $resource */
        foreach (JsonReader::list($data, 'resourceMetrics') as $resource) {
            $resource = JsonReader::object($resource, 'resourceMetrics[]');
            $attributes = JsonReader::attributes(JsonReader::object(JsonReader::field($resource, 'resource') ?? [], 'resource'));
            /** @var mixed $scopeMetrics */
            foreach (JsonReader::list($resource, 'scopeMetrics') as $scopeMetrics) {
                $scopeMetrics = JsonReader::object($scopeMetrics, 'scopeMetrics[]');
                $scope = JsonReader::object(JsonReader::field($scopeMetrics, 'scope') ?? [], 'scope');
                $metrics = [];
                /** @var mixed $metric */
                foreach (JsonReader::list($scopeMetrics, 'metrics') as $metric) {
                    $metric = self::metric($metric);
                    $metric === null or $metrics[] = $metric;
                }
                $result[] = [
                    'resource' => ['attributes' => $attributes],
                    'scope' => ['name' => JsonReader::string($scope, 'name'), 'version' => JsonReader::string($scope, 'version')],
                    'metrics' => $metrics,
                ];
            }
        }

        return new OtlpMetrics($result, $time);
    }

    #[\Override]
    public function createSuccessResponse(): ResponseInterface
    {
        return new Response(200, ['Content-Type' => self::CONTENT_TYPE], '{}');
    }

    /**
     * @return MetricData|null Null for a metric without data, which OTLP allows.
     */
    private static function metric(mixed $data): ?array
    {
        $data = JsonReader::object($data, 'metrics[]');
        foreach (self::TYPES as $type) {
            if (!JsonReader::has($data, $type)) {
                continue;
            }

            $body = JsonReader::object(JsonReader::field($data, $type) ?? [], $type);
            return [
                'name' => JsonReader::string($data, 'name'),
                'description' => JsonReader::string($data, 'description'),
                'unit' => JsonReader::string($data, 'unit'),
                'type' => $type,
                'monotonic' => $type === 'sum' && JsonReader::has($body, 'isMonotonic') && JsonReader::bool($body, 'isMonotonic'),
                'temporality' => match ($type) {
                    'gauge' => '',
                    // A summary is cumulative by the OTLP spec
                    'summary' => 'cumulative',
                    default => self::temporality($body),
                },
                'dataPoints' => \array_map(
                    static fn(mixed $point): array => self::dataPoint($point, $type),
                    JsonReader::list($body, 'dataPoints'),
                ),
            ];
        }

        return null;
    }

    /**
     * @return DataPointData
     */
    private static function dataPoint(mixed $data, string $type): array
    {
        $data = JsonReader::object($data, 'dataPoints[]');

        $traceId = $spanId = null;
        $exemplars = [];
        /** @var mixed $exemplar */
        foreach (JsonReader::list($data, 'exemplars') as $exemplar) {
            $exemplar = JsonReader::object($exemplar, 'exemplars[]');
            $trace = JsonReader::id($exemplar, 'traceId', JsonReader::TRACE_ID_BYTES);
            $span = JsonReader::id($exemplar, 'spanId', JsonReader::SPAN_ID_BYTES);
            // The point names the trace of its first exemplar that has one
            if ($traceId === null) {
                $traceId = $trace;
                $spanId = $span;
            }
            $value = match (true) {
                JsonReader::has($exemplar, 'asDouble') => JsonReader::double(JsonReader::field($exemplar, 'asDouble')),
                JsonReader::has($exemplar, 'asInt') => (float) JsonReader::int64($exemplar, 'asInt'),
                default => 0.0,
            };
            if ($trace !== null && $span !== null && \is_float($value) && \count($exemplars) < self::MAX_EXEMPLARS) {
                $exemplars[] = [
                    'timeUnixNano' => JsonReader::timestamp($exemplar, 'timeUnixNano'),
                    'value' => $value,
                    'traceId' => $trace,
                    'spanId' => $span,
                ];
            }
        }

        $point = [
            'timeUnixNano' => JsonReader::timestamp($data, 'timeUnixNano'),
            'attributes' => JsonReader::attributes($data),
            'value' => 0.0,
            'count' => null,
            'sum' => null,
            'min' => null,
            'max' => null,
            'traceId' => $traceId,
            'spanId' => $spanId,
        ];
        $start = JsonReader::timestamp($data, 'startTimeUnixNano');
        $start > 0 and $point['startTimeUnixNano'] = $start;
        $exemplars === [] or $point['exemplars'] = $exemplars;

        if ($type === 'gauge' || $type === 'sum') {
            $point['value'] = match (true) {
                JsonReader::has($data, 'asDouble') => self::number(JsonReader::field($data, 'asDouble')),
                JsonReader::has($data, 'asInt') => (float) JsonReader::int64($data, 'asInt'),
                default => 0.0,
            };

            return $point;
        }

        $count = JsonReader::integer($data, 'count', 0, \PHP_INT_MAX, clamp: true);
        $point['count'] = $count;
        foreach (['sum', 'min', 'max'] as $key) {
            JsonReader::has($data, $key) and $point[$key] = self::number(JsonReader::field($data, $key));
        }
        $point['value'] = $count > 0 && $point['sum'] !== null ? $point['sum'] / (float) $count : $point['sum'] ?? 0.0;

        return match ($type) {
            'histogram' => self::explicitBuckets($data, $point),
            'exponentialHistogram' => self::exponentialBuckets($data, $point),
            default => self::quantiles($data, $point),
        };
    }

    /**
     * @return ''|'delta'|'cumulative'
     */
    private static function temporality(array $body): string
    {
        /** @var mixed $value */
        $value = JsonReader::field($body, 'aggregationTemporality');

        return match ($value) {
            1, '1', 'AGGREGATION_TEMPORALITY_DELTA' => 'delta',
            2, '2', 'AGGREGATION_TEMPORALITY_CUMULATIVE' => 'cumulative',
            default => '',
        };
    }

    /**
     * @param DataPointData $point
     * @return DataPointData
     */
    private static function explicitBuckets(array $data, array $point): array
    {
        $bounds = self::finite(JsonReader::list($data, 'explicitBounds'));
        $counts = self::counts(JsonReader::list($data, 'bucketCounts'));
        if ($bounds !== null && $bounds !== [] && $counts !== null && \count($counts) === \count($bounds) + 1) {
            $point['bounds'] = $bounds;
            $point['bucketCounts'] = $counts;
        }

        return $point;
    }

    /**
     * @param DataPointData $point
     * @return DataPointData
     */
    private static function exponentialBuckets(array $data, array $point): array
    {
        $point['scale'] = JsonReader::integer($data, 'scale', -10, 20, clamp: true);
        $point['zeroCount'] = (float) JsonReader::integer($data, 'zeroCount', 0, \PHP_INT_MAX, clamp: true);
        foreach (['positive', 'negative'] as $side) {
            if (!JsonReader::has($data, $side)) {
                continue;
            }
            $buckets = JsonReader::object(JsonReader::field($data, $side) ?? [], $side);
            $counts = self::counts(JsonReader::list($buckets, 'bucketCounts'));
            if ($counts !== null && $counts !== []) {
                $point[$side] = [
                    'offset' => JsonReader::integer($buckets, 'offset', -(2 ** 31), 2 ** 31 - 1),
                    'counts' => $counts,
                ];
            }
        }

        return $point;
    }

    /**
     * @param DataPointData $point
     * @return DataPointData
     */
    private static function quantiles(array $data, array $point): array
    {
        $quantiles = [];
        /** @var mixed $item */
        foreach (JsonReader::list($data, 'quantileValues') as $item) {
            $item = JsonReader::object($item, 'quantileValues[]');
            $quantile = JsonReader::double(JsonReader::field($item, 'quantile') ?? 0);
            $value = JsonReader::double(JsonReader::field($item, 'value') ?? 0);
            \is_float($quantile) && \is_float($value) and $quantiles[self::quantileKey($quantile)] = $value;
        }
        $quantiles === [] or $point['quantiles'] = $quantiles;

        return $point;
    }

    /**
     * The shortest text of a share, as Go writes it: `0.5`, `0.99`, `1`.
     */
    private static function quantileKey(float $quantile): string
    {
        $text = \rtrim(\rtrim(\sprintf('%.15F', $quantile), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    /**
     * @return list<float>|null Null when one is not a finite number.
     */
    private static function finite(array $values): ?array
    {
        $out = [];
        /** @var mixed $value */
        foreach ($values as $value) {
            $double = JsonReader::double($value);
            if (!\is_float($double)) {
                return null;
            }
            $out[] = $double;
        }

        return $out;
    }

    /**
     * The `uint64` counts of buckets, as numbers or digit strings.
     *
     * @return list<float>|null Null when one is not a count.
     */
    private static function counts(array $values): ?array
    {
        $out = [];
        /** @var mixed $value */
        foreach ($values as $value) {
            $count = match (true) {
                \is_int($value) => $value,
                \is_string($value) => JsonReader::parseIntegerString($value),
                \is_float($value) && \floor($value) === $value => $value,
                default => null,
            };
            if ($count === null || $count < 0 || !\is_finite((float) $count)) {
                return null;
            }
            $out[] = (float) $count;
        }

        return $out;
    }

    /**
     * A finite double; `NaN` and infinities read as 0.
     */
    private static function number(mixed $value): float
    {
        $double = JsonReader::double($value);

        return \is_float($double) ? $double : 0.0;
    }
}
