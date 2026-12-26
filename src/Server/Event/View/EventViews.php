<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Event\View;

use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Facets;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Telemetry\LogLevel;
use Buggregator\Trap\Support\Json;
use Internal\Container\Container;

/**
 * The views of the modules, in the module list order, then {@see PayloadSummary} and the views of
 * {@see ProvidesDefaultViews}.
 * The views that implement {@see EventFields} give the fields of the events, in the same order, those that
 * implement {@see TraceErrors} the error events of traces, and those that implement {@see EventPayload} the
 * payloads of `event_get`.
 *
 * @internal
 */
final class EventViews
{
    /** The field of the trace ID the web UI reads from an event, for `trace_get` and `logs_list`. */
    public const TRACE_ID = 'trace_id';

    /** The event types the web UI reads a trace ID of, into the {@see Facets::TRACE} facet. */
    private const TRACED_TYPES = ['monolog', 'sentry', 'smtp', 'http-dump', 'profiler'];

    /** The event type of the log records of the feed. */
    private const LOG_TYPE = 'monolog';

    /** @var list<EventView> */
    private readonly array $views;

    public function __construct(Modules $modules, Container $container)
    {
        $views = [];
        foreach ($modules->implementing(ProvidesEventViews::class) as $module) {
            foreach ($module->eventViews() as $class) {
                $views[] = $container->get($class);
            }
        }

        $views[] = $container->get(PayloadSummary::class);
        foreach ($modules->implementing(ProvidesDefaultViews::class) as $module) {
            foreach ($module->defaultViews() as $class) {
                $views[] = $container->get($class);
            }
        }
        $this->views = $views;
    }

    /**
     * @return non-empty-string The event type when no view knows the event.
     */
    public function summary(Event $event): string
    {
        foreach ($this->views as $view) {
            try {
                $summary = $view->summary($event);
            } catch (\Throwable) {
                // A payload of an unexpected shape must not fail the whole listing
                continue;
            }

            if ($summary !== null) {
                return $summary;
            }
        }

        return $event->type;
    }

    /**
     * @return array<non-empty-string, scalar|list<scalar>> Without empty strings and lists; empty when no
     *         provider knows the event.
     */
    public function fields(Event $event): array
    {
        $fields = $this->viewFields($event);
        $trace = \in_array($event->type, self::TRACED_TYPES, true) ? $event->facets[Facets::TRACE][0] ?? null : null;
        $trace === null or $fields[self::TRACE_ID] = $trace;

        return $fields;
    }

    /**
     * @return array<non-empty-string, list<non-empty-string>> Event type => field names; for a type several
     *         providers know, the names of the first one.
     */
    public function fieldNames(): array
    {
        $names = [];
        foreach ($this->views as $view) {
            $view instanceof EventFields and $names += $view->fieldNames();
        }

        foreach (self::TRACED_TYPES as $type) {
            isset($names[$type]) and $names[$type][] = self::TRACE_ID;
        }

        return $names;
    }

    /**
     * @return string The JSON of the payload when no view knows the event.
     */
    public function text(Record $record): string
    {
        foreach ($this->views as $view) {
            $text = $view->text($record);
            if ($text !== null) {
                return $text;
            }
        }

        try {
            return Json::encode($record->event->payload, \JSON_PRETTY_PRINT);
        } catch (\JsonException $e) {
            return 'The event has no text view: ' . $e->getMessage();
        }
    }

    /**
     * @return array<array-key, mixed>|\JsonSerializable The payload of {@see EventPayload} views, else the whole
     *         payload the web UI gets.
     */
    public function payload(Event $event): array|\JsonSerializable
    {
        foreach ($this->views as $view) {
            $payload = $view instanceof EventPayload ? $view->payload($event) : null;
            if ($payload !== null) {
                return $payload;
            }
        }

        return $event->payload;
    }

    /**
     * The error event of a trace the views of {@see TraceErrors} tell, as a Sentry error.
     */
    public function traceError(Event $event): ?TraceError
    {
        foreach ($this->views as $view) {
            if (!$view instanceof TraceErrors) {
                continue;
            }

            try {
                $error = $view->traceError($event);
            } catch (\Throwable) {
                continue;
            }

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * A log record of the feed with a trace ID: a Monolog record, the only log lines that are events.
     *
     * @return array{non-empty-string, bool}|null The trace ID in lower case, and whether the record is of the
     *         `error` or `fatal` level of {@see LogLevel}.
     */
    public function traceLog(Event $event): ?array
    {
        $trace = $event->type === self::LOG_TYPE ? $event->facets[Facets::TRACE][0] ?? null : null;

        return $trace === null
            ? null
            : [\strtolower($trace), LogLevel::isError(LogLevel::of($event->facets[Facets::LEVEL][0] ?? ''))];
    }

    /**
     * @return array<non-empty-string, scalar|list<scalar>>
     */
    private function viewFields(Event $event): array
    {
        foreach ($this->views as $view) {
            if (!$view instanceof EventFields) {
                continue;
            }

            try {
                $fields = $view->fields($event);
            } catch (\Throwable) {
                // A payload of an unexpected shape must not fail the whole listing
                continue;
            }

            if ($fields !== null) {
                return \array_filter($fields, static fn(mixed $value): bool => $value !== '' && $value !== []);
            }
        }

        return [];
    }
}
