<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api\Metrics;

use Buggregator\Trap\Module\Sentry\Frontend\Api\Scope;
use Buggregator\Trap\Server\Telemetry\Metric;

/**
 * The query of a metrics request of the UI, read from the raw query string: `name` may repeat, and the keys of
 * `attr.<key>` keep their dots.
 *
 * @internal
 */
final class Request
{
    public const MAX_NAMES = 100;

    /**
     * @param array<string, list<string>> $params
     * @param list<string> $names Exact names; any when empty.
     */
    private function __construct(
        private readonly array $params,
        public readonly array $names,
    ) {}

    /**
     * @throws \InvalidArgumentException With the message for a 400.
     */
    public static function fromQueryString(string $query): self
    {
        $params = [];
        foreach (\explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = \explode('=', $pair, 2) + [1 => ''];
            $params[\urldecode($name)][] = \urldecode($value);
        }

        $names = \array_values(\array_filter($params['name'] ?? [], static fn(string $name): bool => $name !== ''));
        \count($names) > self::MAX_NAMES
            and throw new \InvalidArgumentException(\sprintf('name: at most %d in one request', self::MAX_NAMES));
        \in_array(self::first($params, 'source'), ['', 'sentry', 'otel'], true)
            or throw new \InvalidArgumentException('source must be sentry or otel');

        return new self($params, $names);
    }

    public function get(string $key): string
    {
        return self::first($this->params, $key);
    }

    /**
     * Whether a point is of the asked metrics: name, search, type, unit, source, service and project.
     */
    public function matches(Metric $metric): bool
    {
        $exact = static fn(string $wanted, ?string $value): bool => $wanted === '' || $wanted === (string) $value;
        $search = $this->get('search');

        return ($this->names === [] || \in_array($metric->name, $this->names, true))
            && ($search === '' || \stripos($metric->name, $search) !== false)
            && $exact($this->get('type'), $metric->type)
            && $exact($this->get('unit'), $metric->unit)
            && $exact($this->get('source'), $metric->source->value)
            && $exact($this->get('service'), $metric->service)
            && $exact($this->get('project'), $metric->project);
    }

    /**
     * The period asked for: `from` and `to`, else `window` back from now (`15m`, `24h`, `7d`, minutes as a
     * number, `all` for no bound); without either the last 60 minutes.
     *
     * @return array{float|null, float|null} Unix seconds; null for no bound.
     */
    public function period(float $now): array
    {
        $from = Scope::parseTime($this->get('from'));
        $to = Scope::parseTime($this->get('to'));
        if ($from !== null || $to !== null) {
            return [$from, $to];
        }

        $window = \trim($this->get('window'));
        if ($window === 'all' || $window === '0') {
            return [null, null];
        }
        if (\preg_match('/^\d++$/', $window) === 1 && (int) $window > 0 && (int) $window <= 10080) {
            return [$now - (float) ((int) $window * 60), null];
        }

        return [$now - (float) (Scope::parseWindow($window) ?? 3600), null];
    }

    /**
     * The values `attr.<key>=<value>` asks the series to have.
     *
     * @return array<string, string>
     * @throws \InvalidArgumentException
     */
    public function attributes(): array
    {
        $out = [];
        foreach ($this->params as $param => $values) {
            if (!\str_starts_with((string) $param, 'attr.')) {
                continue;
            }
            $key = \substr((string) $param, 5);
            ($key === '' || \strpbrk($key, '"\\') !== false)
                and throw new \InvalidArgumentException('attr.<key>: a key without quotes or backslashes');
            $out[$key] = $values[0];
        }

        return $out;
    }

    /**
     * @param array<string, list<string>> $params
     */
    private static function first(array $params, string $key): string
    {
        return $params[$key][0] ?? '';
    }
}
