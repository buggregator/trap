<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

/**
 * An error event of a trace, as `trace_get` lists it among the related errors: a Sentry error with the trace ID.
 *
 * @internal
 */
final class TraceError
{
    /**
     * @param non-empty-string $uuid The event, for `event_get`.
     * @param non-empty-string $traceId In lower case.
     * @param string|null $spanId The span the error was raised in, when the SDK tells it.
     * @param array{file: string, line: int|null, function: string|null}|null $frame Where it was thrown.
     * @param float $timestamp When the event was caught.
     */
    public function __construct(
        public readonly string $uuid,
        public readonly string $project,
        public readonly string $traceId,
        public readonly ?string $spanId,
        public readonly ?string $type,
        public readonly ?string $value,
        public readonly ?array $frame,
        public readonly float $timestamp,
    ) {}
}
