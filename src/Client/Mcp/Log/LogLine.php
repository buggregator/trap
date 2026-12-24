<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Log;

use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A log line of any source: a Monolog record, which is an event too, a Sentry log or an OpenTelemetry log.
 *
 * @see spec/mcp/tools/logs_list.md#output
 */
final class LogLine
{
    /**
     * @internal Built by the client: a test that needs a line gets it through a fake transport.
     *
     * @param 'monolog'|'sentry'|'otel'|string $source
     * @param non-empty-string $id The ID of the line, the same across its versions; of a Monolog record, the UUID of
     *        its event.
     * @param string $level `trace`, `debug`, `info`, `warn`, `error` or `fatal`; else the level as sent, in lower
     *        case.
     * @param string $levelName The level as sent; empty when none was.
     * @param string $body The message.
     * @param string|null $channel Of a Monolog record.
     * @param string|null $serviceName Of a Sentry or OpenTelemetry log.
     * @param string|null $spanId Of a Sentry or OpenTelemetry log.
     * @param float|null $timestamp When the line was made: Unix seconds, the microseconds as the fraction; null when
     *        it came without a time.
     * @param string $project `default` for a line sent without one.
     * @param array<array-key, mixed>|null $attributes `context` and `extra` of a Monolog record, each as sent; the
     *        attributes of a log as sent, null when it has none.
     */
    public function __construct(
        public readonly string $source,
        public readonly string $id,
        public readonly string $level,
        public readonly string $levelName,
        public readonly string $body,
        public readonly ?string $channel,
        public readonly ?string $serviceName,
        public readonly ?string $traceId,
        public readonly ?string $spanId,
        public readonly ?float $timestamp,
        public readonly string $project,
        public readonly ?array $attributes,
        private readonly Caller $client,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data A line of `logs_list` or `logs_wait`.
     *
     * @throws McpException
     */
    public static function fromArray(array $data, Caller $client): self
    {
        $where = 'a log line';
        $id = Data::string($data, 'id', $where);
        $id === '' and throw new ProtocolError('A log line has an empty `id`.');

        return new self(
            Data::string($data, 'source', $where),
            $id,
            Data::string($data, 'level', $where),
            Data::string($data, 'level_name', $where),
            Data::string($data, 'body', $where),
            Data::optionalString($data, 'channel', $where),
            Data::optionalString($data, 'service_name', $where),
            Data::optionalString($data, 'trace_id', $where),
            Data::optionalString($data, 'span_id', $where),
            Data::optionalFloat($data, 'timestamp', $where),
            Data::string($data, 'project', $where),
            Data::optionalArray($data, 'attributes', $where),
            $client,
        );
    }

    /**
     * The event of a Monolog record. Null when the event is gone, and for a Sentry or OpenTelemetry log, which is no
     * event.
     *
     * @throws McpException
     */
    public function event(): ?Event
    {
        if ($this->source !== 'monolog') {
            return null;
        }

        try {
            return Event::get($this->client, $this->id);
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * @return array<string, mixed> The data of the line, without the client it came from.
     */
    public function __debugInfo(): array
    {
        return [
            'source' => $this->source,
            'id' => $this->id,
            'level' => $this->level,
            'levelName' => $this->levelName,
            'body' => $this->body,
            'channel' => $this->channel,
            'serviceName' => $this->serviceName,
            'traceId' => $this->traceId,
            'spanId' => $this->spanId,
            'timestamp' => $this->timestamp,
            'project' => $this->project,
            'attributes' => $this->attributes,
        ];
    }
}
