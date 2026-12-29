<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Telemetry\View;

use Buggregator\Trap\Server\Telemetry\Source;
use Buggregator\Trap\Server\Telemetry\Span;
use Buggregator\Trap\Server\Telemetry\Transaction;
use Buggregator\Trap\Support\Json;

/**
 * The text the search of a {@see TraceFilter} reads, a line each: the name of a node of the trace, its status
 * message, the name of an event of it such as `exception`, and an attribute of a node, an event or a resource as
 * `key=value`.
 *
 * OTel parts have their kind, status, events and links under `otel.*` attributes, as the telemetry mapper keeps
 * them; those are read, not listed. A Sentry span is named `op: description`, and a failure status, such as
 * `internal_error`, is its status message.
 *
 * @internal
 */
final class TraceText
{
    /** Attributes the telemetry mapper adds to an OTel span. */
    public const OTEL_KEYS = [
        'otel.kind', 'otel.status_code', 'otel.status_description', 'otel.events', 'otel.links',
        'otel.resource', 'otel.scope',
    ];

    public static function of(TraceSummary $trace): string
    {
        $lines = [];
        foreach ($trace->nodes as $node) {
            $otel = $node->source === Source::Otel;
            $lines[] = self::name($node);
            $message = self::statusMessage($node);
            $message === '' or $lines[] = $message;
            self::attributes(
                $otel ? \array_diff_key($node->attributes, \array_flip(self::OTEL_KEYS)) : $node->attributes,
                $lines,
            );
            foreach ($otel ? self::events($node->attributes['otel.events'] ?? null) : [] as [$name, $attributes]) {
                $lines[] = $name;
                self::attributes($attributes, $lines);
            }
        }

        foreach (self::resources($trace) as $attributes) {
            self::attributes($attributes, $lines);
        }

        return \implode("\n", $lines);
    }

    /**
     * The name of a node: of a transaction, its op when it has none; of a Sentry span `op: description`, of an
     * OTel span its name.
     */
    public static function name(Span|Transaction $node): string
    {
        if ($node instanceof Transaction) {
            return $node->name === '' ? $node->op : $node->name;
        }

        return match (true) {
            $node->source === Source::Otel, $node->op === '' => $node->description,
            $node->description === '' => $node->op,
            default => "$node->op: $node->description",
        };
    }

    /**
     * @return list<array<array-key, mixed>> The distinct resource attributes of the OTel parts.
     */
    public static function resources(TraceSummary $trace): array
    {
        $result = [];
        foreach ([...$trace->transactions, ...$trace->spans] as $part) {
            /** @var mixed $resource */
            $resource = $part->attributes['otel.resource'] ?? null;
            \is_array($resource) && $resource !== [] && !\in_array($resource, $result, true) and $result[] = $resource;
        }

        return $result;
    }

    /**
     * Of an OTel part its status description; of a Sentry one a failure status.
     */
    private static function statusMessage(Span|Transaction $node): string
    {
        if ($node->source !== Source::Otel) {
            return Span::isErrorStatus($node->status) ? $node->status : '';
        }

        /** @var mixed $message */
        $message = $node->attributes['otel.status_description'] ?? '';

        return \is_string($message) ? $message : '';
    }

    /**
     * @return list<array{string, array<array-key, mixed>}> The name and the attributes of each event.
     */
    private static function events(mixed $events): array
    {
        $result = [];
        foreach (\is_array($events) ? $events : [] as $event) {
            if (!\is_array($event)) {
                continue;
            }

            /** @var mixed $name */
            $name = $event['name'] ?? '';
            /** @var mixed $attributes */
            $attributes = $event['attributes'] ?? null;
            $result[] = [\is_string($name) ? $name : '', \is_array($attributes) ? $attributes : []];
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @param list<string> $lines
     */
    private static function attributes(array $attributes, array &$lines): void
    {
        /** @var mixed $value */
        foreach ($attributes as $key => $value) {
            $lines[] = $key . '=' . (\is_scalar($value) ? (string) $value : self::json($value));
        }
    }

    private static function json(mixed $value): string
    {
        try {
            return Json::encode($value);
        } catch (\JsonException) {
            return '';
        }
    }
}
