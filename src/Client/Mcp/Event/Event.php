<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Caller;
use Buggregator\Trap\Client\Mcp\Internal\Check;
use Buggregator\Trap\Client\Mcp\Internal\Data;
use Buggregator\Trap\Client\Mcp\Log\LogLine;

/**
 * An event the server caught: a dump, a log record, an exception, a mail, an HTTP request, a profile...
 *
 * The methods that call the server go through the client the event came from, with its timeout.
 *
 * @see spec/mcp/conventions.md#event-fields
 */
final class Event
{
    /** @var array<int, string> The texts read, by their length. */
    private array $texts = [];

    private ?Payload $payload = null;

    /** @var array<array-key, mixed>|null The answer of `event_get` the event was read from, for {@see payload()}. */
    private ?array $payloadAnswer = null;

    /**
     * @internal Built by the client: a test that needs an event gets it through a fake transport.
     *
     * @param non-empty-string $uuid
     * @param non-empty-string $type As `var-dump`, `smtp`, `monolog`, `sentry`, `http-dump`, `profiler`.
     * @param string $project `default` for an event sent without a project.
     * @param float $timestamp When the event was caught: Unix seconds, the microseconds as the fraction.
     * @param bool $isSticky Came to stay on top of the list of the web UI.
     * @param string|null $replaceKey The key the event is updated in place by.
     * @param string $summary One line about the event.
     * @param array<string, string|int|float|list<string|int|float>> $fields The fields `where` filters by.
     * @param string|null $text The text of the event, as {@see read()} gives it without the header line, cut at the
     *        length of `withText()`; null when the query asked for no text.
     */
    public function __construct(
        public readonly string $uuid,
        public readonly string $type,
        public readonly string $project,
        public readonly float $timestamp,
        public readonly bool $isPinned,
        public readonly bool $isSticky,
        public readonly ?string $replaceKey,
        public readonly string $summary,
        public readonly array $fields,
        public readonly ?string $text,
        private readonly Caller $client,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data An event of `events_list`, `events_wait` or `event_get`.
     *
     * @throws McpException
     */
    public static function fromArray(array $data, Caller $client): self
    {
        $where = 'an event';
        $uuid = Data::string($data, 'uuid', $where);
        $type = Data::string($data, 'type', $where);
        $uuid !== '' && $type !== '' or throw new ProtocolError('An event has an empty `uuid` or `type`.');
        /** @var array<string, string|int|float|list<string|int|float>> $fields */
        $fields = Data::array($data, 'fields', $where);

        return new self(
            $uuid,
            $type,
            Data::string($data, 'project', $where),
            Data::float($data, 'timestamp', $where),
            Data::bool($data, 'is_pinned', $where),
            Data::bool($data, 'is_sticky', $where, false),
            Data::optionalString($data, 'replace_key', $where),
            Data::string($data, 'summary', $where),
            $fields,
            Data::optionalString($data, 'text', $where),
            $client,
        );
    }

    /**
     * @internal
     *
     * @throws NotFound
     * @throws McpException
     */
    public static function get(Caller $client, string $uuid): self
    {
        $uuid === '' and throw new \InvalidArgumentException('The UUID of an event must not be empty.');

        // `events_list` has no UUID filter: the payload format is the one call that gives the fields by UUID
        $data = $client->structured('event_get', ['uuid' => $uuid, 'format' => 'payload']);
        $event = self::fromArray($data, $client);
        // Parsed on the first `payload()`: a payload the client fails to read leaves the event readable
        $event->payloadAnswer = $data;

        return $event;
    }

    /**
     * The text of the event, as a reader sees it: the header line, the summary, an empty line and the body. Each
     * length is read once.
     *
     * @param int $maxLength The length to cut the text at, 100 or more.
     *
     * @throws NotFound The event is gone.
     * @throws McpException
     */
    public function read(int $maxLength = 50_000): string
    {
        Check::range($maxLength, 100, \PHP_INT_MAX, 'maxLength');

        return $this->texts[$maxLength] ??= $this->client
            ->call('event_get', ['uuid' => $this->uuid, 'max_length' => $maxLength])
            ->text();
    }

    /**
     * The payload of the event, as the web UI gets it, and its assets. Read once; an event of
     * {@see \Buggregator\Trap\Client\Mcp::event()}, {@see \Buggregator\Trap\Client\Mcp::findEvent()} or
     * {@see LogLine::event()} has it read already.
     *
     * Read later, of an event updated in place since it was listed, it is the payload of the newer version, as
     * {@see read()} gives that version's text, while the fields of this object stay as listed. Read before an update
     * in place, its assets are gone after it: the update brings assets of its own.
     *
     * @throws NotFound The event is gone.
     * @throws McpException
     */
    public function payload(): Payload
    {
        $this->payload ??= Payload::fromArray(
            $this->payloadAnswer ?? $this->client->structured('event_get', ['uuid' => $this->uuid, 'format' => 'payload']),
            $this->client,
        );
        $this->payloadAnswer = null;

        return $this->payload;
    }

    /**
     * Pins the event: a clear keeps it, and newer events push it out last.
     *
     * @return self The event as the server keeps it now; this object keeps its old `isPinned`.
     *
     * @throws NotFound The event is gone.
     * @throws McpException
     */
    public function pin(): self
    {
        return $this->withPin(true);
    }

    /**
     * @return self The event as the server keeps it now; this object keeps its old `isPinned`.
     *
     * @throws NotFound The event is gone.
     * @throws McpException
     */
    public function unpin(): self
    {
        return $this->withPin(false);
    }

    /**
     * @throws NotFound The event is gone already.
     * @throws McpException
     */
    public function delete(): void
    {
        $this->client->structured('event_delete', ['uuid' => $this->uuid]);
    }

    /**
     * @return array<string, mixed> The data of the event, without the client it came from.
     */
    public function __debugInfo(): array
    {
        return [
            'uuid' => $this->uuid,
            'type' => $this->type,
            'project' => $this->project,
            'timestamp' => $this->timestamp,
            'isPinned' => $this->isPinned,
            'isSticky' => $this->isSticky,
            'replaceKey' => $this->replaceKey,
            'summary' => $this->summary,
            'fields' => $this->fields,
            'text' => $this->text,
        ];
    }

    /**
     * The UUID the server answers with is the one the event is stored under: it differs from this one only for an
     * event reached by the UUID an update in place came with. Either way it is the same event, so a payload read
     * already goes with it.
     *
     * @throws McpException
     */
    private function withPin(bool $pinned): self
    {
        $answer = $this->client->structured('event_pin', ['uuid' => $this->uuid, 'pinned' => $pinned]);
        $uuid = Data::string($answer, 'uuid', 'the result of `event_pin`');

        $event = new self(
            $uuid === '' ? $this->uuid : $uuid,
            $this->type,
            $this->project,
            $this->timestamp,
            Data::bool($answer, 'is_pinned', 'the result of `event_pin`'),
            $this->isSticky,
            $this->replaceKey,
            $this->summary,
            $this->fields,
            $this->text,
            $this->client,
        );
        $event->payload = $this->payload;
        $event->payloadAnswer = $this->payloadAnswer;

        return $event;
    }
}
