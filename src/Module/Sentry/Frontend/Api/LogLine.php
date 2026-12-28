<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Telemetry\Log;
use Buggregator\Trap\Server\Telemetry\LogLevel;

/**
 * A line of the one log stream of every source, as buggregator/server lists it: a Monolog record of the feed,
 * or a Sentry or OpenTelemetry log. Levels are the one vocabulary of {@see LogLevel}; `level_name` keeps the level
 * as it was sent.
 *
 * @internal
 */
final class LogLine
{
    public const MONOLOG = 'monolog';
    public const LEVELS = LogLevel::LEVELS;

    /**
     * @param non-empty-string $id
     * @param non-empty-string $source `monolog`, `sentry` or `otel`.
     * @param non-empty-string $project
     * @param float|null $time Unix seconds.
     */
    private function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly string $level,
        public readonly string $levelName,
        public readonly string $body,
        public readonly ?string $channel,
        public readonly ?string $service,
        public readonly ?string $traceId,
        public readonly ?string $spanId,
        public readonly ?float $time,
        public readonly string $project,
        public readonly mixed $attributes,
    ) {}

    /**
     * @return self|null Null for an event that is not a Monolog record.
     */
    public static function fromEvent(Event $event): ?self
    {
        $payload = $event->payload;
        if ($event->type !== self::MONOLOG || !\is_array($payload)) {
            return null;
        }

        /** @var mixed $levelName */
        $levelName = $payload['level_name'] ?? null;
        $levelName = \is_string($levelName) ? $levelName : '';
        /** @var mixed $message */
        $message = $payload['message'] ?? null;
        /** @var mixed $channel */
        $channel = $payload['channel'] ?? null;
        $channel = \is_string($channel) ? $channel : null;

        return new self(
            id: $event->uuid,
            source: self::MONOLOG,
            // The facet, as the trace list counts by it
            level: self::level($event->facets[Facets::LEVEL][0] ?? ''),
            levelName: $levelName,
            body: \is_scalar($message) ? (string) $message : '',
            channel: $channel,
            service: null,
            traceId: $event->facets[Facets::TRACE][0] ?? null,
            spanId: null,
            time: $event->timestamp,
            project: $event->projectKey(),
            attributes: [
                'context' => $payload['context'] ?? null,
                'extra' => $payload['extra'] ?? null,
            ],
        );
    }

    public static function fromLog(Log $log): self
    {
        return new self(
            id: $log->id,
            source: $log->source->value,
            level: self::level($log->level),
            levelName: $log->level,
            body: $log->body,
            channel: null,
            service: $log->service,
            traceId: $log->traceId,
            spanId: $log->spanId,
            time: $log->time,
            project: $log->project,
            attributes: Json::map($log->attributes),
        );
    }

    /**
     * The level of the vocabulary for a level name as sent: Monolog's `WARNING` is `warn`, `CRITICAL` is `fatal`.
     * A name it doesn't know stays, in lower case.
     */
    public static function level(string $levelName): string
    {
        return LogLevel::of($levelName);
    }

    /**
     * An error or a fatal level of the vocabulary: a line of it is one of the errors of its trace.
     */
    public static function isError(string $level): bool
    {
        return LogLevel::isError($level);
    }

    /**
     * The texts a search looks in: the message, and the string and number values of the attributes at any depth.
     * Not their keys, and not the `type` of a typed Sentry attribute, `{"type": ..., "value": ...}`.
     *
     * @return list<string>
     */
    public function texts(): array
    {
        $texts = [$this->body];
        self::collectTexts($this->attributes, $texts);

        return $texts;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    public function json(): array
    {
        return [
            'source' => $this->source,
            'id' => $this->id,
            'level' => $this->level,
            'level_name' => $this->levelName,
            'body' => $this->body,
            'channel' => $this->channel,
            'service_name' => $this->service,
            'trace_id' => $this->traceId,
            'span_id' => $this->spanId,
            'timestamp' => Json::time($this->time),
            'project' => $this->project,
            'attributes' => $this->attributes,
        ];
    }

    /**
     * The line of {@see self::json()} with Trap's own `time` of the HTTP API: {@see self::unixTime()}.
     *
     * @return array<non-empty-string, mixed>
     */
    public function jsonWithTime(): array
    {
        return $this->json() + ['time' => $this->unixTime()];
    }

    /**
     * The time of the line in Unix seconds; null for a line without a time, and for one that no time argument takes,
     * before 1970 or past the year 9999, so that a listed time passed back as `from` or `to` never fails.
     */
    public function unixTime(): ?float
    {
        return $this->time === null || $this->time < 0.0 || $this->time > Time::MAX_TIMESTAMP ? null : $this->time;
    }

    /**
     * @param list<string> $texts
     * @param-out list<string> $texts
     */
    private static function collectTexts(mixed $value, array &$texts): void
    {
        if (\is_string($value)) {
            $texts[] = $value;
        } elseif (\is_int($value) || \is_float($value)) {
            $texts[] = self::numberText($value);
        } elseif (\is_array($value)) {
            /** @var mixed $item */
            foreach ($value as $key => $item) {
                $key === 'type' && \array_key_exists('value', $value) or self::collectTexts($item, $texts);
            }
        }
    }

    /**
     * A number as JavaScript's `String(n)` writes it, the text the UI searches: the shortest digits that read back
     * the same double, in exponent form from 1e21 and below 1e-6; `-0` is `0`.
     * An int beyond 2^53 is read as the nearest double, as the UI reads it.
     */
    private static function numberText(int|float $number): string
    {
        if (\is_int($number) && \abs($number) <= 2 ** 53) {
            return (string) $number;
        }

        $number = (float) $number;
        if (\is_nan($number)) {
            return 'NaN';
        }
        if (\is_infinite($number)) {
            return $number > 0 ? 'Infinity' : '-Infinity';
        }
        if ($number == 0.0) {
            return '0';
        }

        // The shortest round-trip digits, as `1.0E+20` or `0.30000000000000004`, whatever php.ini sets
        $precision = \ini_set('serialize_precision', '-1');
        $text = \var_export($number, true);
        $precision === false or \ini_set('serialize_precision', $precision);
        \preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:E([+-]\d+))?$/', $text, $match);
        [, $sign, $int, $fraction, $exponent] = $match + ['', '', '0', '', '0'];
        $digits = $int . $fraction;
        // value = 0.digits × 10^point
        $point = \strlen($int) + (int) $exponent;
        $trimmed = \ltrim($digits, '0');
        $point -= \strlen($digits) - \strlen($trimmed);
        $digits = \rtrim($trimmed, '0');
        $count = \strlen($digits);

        return $sign . match (true) {
            $count <= $point && $point <= 21 => $digits . \str_repeat('0', $point - $count),
            $point > 0 && $point <= 21 => \substr($digits, 0, $point) . '.' . \substr($digits, $point),
            $point > -6 && $point <= 0 => '0.' . \str_repeat('0', -$point) . $digits,
            default => ($count === 1 ? $digits : $digits[0] . '.' . \substr($digits, 1))
                . 'e' . ($point - 1 < 0 ? '-' : '+') . \abs($point - 1),
        };
    }
}
