<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Event;

use Buggregator\Trap\Client\Api\Exception\ApiException;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Caller;
use Buggregator\Trap\Client\Api\Internal\Check;
use Buggregator\Trap\Client\Api\Internal\Data;
use Buggregator\Trap\Client\Api\Log\LogLine;

/**
 * An event the server caught: a dump, a log record, an exception, a mail, an HTTP request, a profile...
 *
 * The methods that call the server go through the client the event came from, with its timeout.
 *
 */
final class Event
{
    /** @var array<int, string> The texts read, by their length. */
    private array $texts = [];

    private ?Payload $payload = null;

    /** @var array<array-key, mixed>|null The answer of `GET /api/event/{uuid}/payload`, for {@see payload()}. */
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
     *        length of `withText()` with the header line; null when the query asked for no text, or for an event gone
     *        before its text was read.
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
     * @param array<array-key, mixed> $data An event of `GET /api/events`, of its wait, or of
     *        `GET /api/event/{uuid}/payload`.
     * @param int|null $maxLength Reads the text of the event, cut at this length: {@see self::$text}.
     *
     * @throws ApiException
     */
    public static function fromArray(array $data, Caller $client, ?int $maxLength = null): self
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
            $maxLength === null ? null : self::text($client, $uuid, $maxLength),
            $client,
        );
    }

    /**
     * @internal
     *
     * @throws NotFound
     * @throws ApiException
     */
    public static function get(Caller $client, string $uuid): self
    {
        $uuid === '' and throw new \InvalidArgumentException('The UUID of an event must not be empty.');
        // Another path would be an HTTP dump on the server
        \preg_match('/^[a-f0-9-]+\z/i', $uuid) === 1 or throw new NotFound(
            "No event of the UUID `{$uuid}`: the UUID of an event is hex digits and dashes.",
            'GET',
            self::path($uuid, '/payload'),
            [],
            NotFound::NOT_FOUND,
            404,
        );

        // The object of the payload gives the fields of the list, and the payload with them
        $data = $client->json('GET', self::path($uuid, '/payload'));
        $event = self::fromArray($data, $client);
        // Parsed on the first `payload()`: a payload the client fails to read leaves the event readable
        $event->payloadAnswer = $data;

        return $event;
    }

    /**
     * The path of the event, or of a route under it.
     *
     * @param non-empty-string $uuid
     *
     * @return non-empty-string
     */
    public static function path(string $uuid, string $route = ''): string
    {
        return '/api/event/' . \rawurlencode($uuid) . $route;
    }

    /**
     * The text of the event, as a reader sees it: the header line, the summary, an empty line and the body. Each
     * length is read once.
     *
     * @param int $maxLength The length to cut the text at, 100 or more.
     *
     * @throws NotFound The event is gone.
     * @throws ApiException
     */
    public function read(int $maxLength = 50_000): string
    {
        Check::range($maxLength, 100, Check::MAX_NUMBER, 'maxLength');

        return $this->texts[$maxLength] ??= $this->client->body(self::path($this->uuid, '/text'), ['max_length' => $maxLength]);
    }

    /**
     * The payload of the event, as the web UI gets it, and its assets. Read once; an event of
     * {@see \Buggregator\Trap\Client\Api::event()}, {@see \Buggregator\Trap\Client\Api::findEvent()} or
     * {@see LogLine::event()} has it read already.
     *
     * Read later, of an event updated in place since it was listed, it is the payload of the newer version, as
     * {@see read()} gives that version's text, while the fields of this object stay as listed. Read before an update
     * in place, its assets are gone after it: the update brings assets of its own.
     *
     * @throws NotFound The event is gone.
     * @throws ApiException
     */
    public function payload(): Payload
    {
        $this->payload ??= Payload::fromArray(
            $this->payloadAnswer ?? $this->client->json('GET', self::path($this->uuid, '/payload')),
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
     * @throws ApiException
     */
    public function pin(): self
    {
        return $this->withPin(true);
    }

    /**
     * @return self The event as the server keeps it now; this object keeps its old `isPinned`.
     *
     * @throws NotFound The event is gone.
     * @throws ApiException
     */
    public function unpin(): self
    {
        return $this->withPin(false);
    }

    /**
     * @throws NotFound The event is gone already.
     * @throws ApiException
     */
    public function delete(): void
    {
        $path = self::path($this->uuid);
        Data::int($this->client->json('DELETE', $path), 'deleted', "the answer of `DELETE {$path}`") > 0
            or throw new NotFound("`DELETE {$path}` found no event of the UUID.", 'DELETE', $path, [], NotFound::NOT_FOUND, 200);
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
     * The text of a listed event without its header line; null for an event gone before it was read.
     *
     * @param non-empty-string $uuid
     *
     * @throws ApiException
     */
    private static function text(Caller $client, string $uuid, int $maxLength): ?string
    {
        try {
            return self::body($client->body(self::path($uuid, '/text'), ['max_length' => $maxLength]));
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * The text without its header line.
     */
    private static function body(string $text): string
    {
        return \explode("\n", $text, 2)[1] ?? '';
    }

    /**
     * The UUID the server answers with is the one the event is stored under: it differs from this one only for an
     * event reached by the UUID an update in place came with. Either way it is the same event, so a payload read
     * already goes with it.
     *
     * @throws ApiException
     */
    private function withPin(bool $pinned): self
    {
        $path = self::path($this->uuid, '/pin');
        $answer = $this->client->json($pinned ? 'POST' : 'DELETE', $path);
        $where = 'the answer of `' . ($pinned ? 'POST' : 'DELETE') . " {$path}`";
        $uuid = Data::string($answer, 'uuid', $where);

        $event = new self(
            $uuid === '' ? $this->uuid : $uuid,
            $this->type,
            $this->project,
            $this->timestamp,
            Data::bool($answer, 'is_pinned', $where),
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
