<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Telemetry\Log;

/**
 * A line of the one log stream of every source, as buggregator/server lists it: a Monolog record of the feed,
 * or a Sentry or OpenTelemetry log. Levels are one vocabulary: `trace`, `debug`, `info`, `warn`, `error`, `fatal`;
 * `level_name` keeps the level as it was sent.
 *
 * @internal
 */
final class LogLine
{
    public const MONOLOG = 'monolog';

    /** Monolog levels that are not in the vocabulary */
    private const MONOLOG_LEVELS = [
        '' => 'info',
        'warning' => 'warn',
        'notice' => 'info',
        'critical' => 'fatal',
        'alert' => 'fatal',
        'emergency' => 'fatal',
    ];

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
            level: self::monologLevel($event->facets[Facets::LEVEL][0] ?? ''),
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
            level: \strtolower($log->level),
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
     * The level of the vocabulary for a Monolog level name: `WARNING` is `warn`, `CRITICAL` is `fatal`.
     */
    public static function monologLevel(string $levelName): string
    {
        $lower = \strtolower($levelName);
        return self::MONOLOG_LEVELS[$lower] ?? $lower;
    }

    /**
     * An error or a fatal level of the vocabulary: a line of it is one of the errors of its trace.
     */
    public static function isError(string $level): bool
    {
        return $level === 'error' || $level === 'fatal';
    }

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
}
