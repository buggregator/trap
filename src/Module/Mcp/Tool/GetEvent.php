<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\Resource\EventAssets;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Mcp\ToolResult;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Server\Event\View\EventViews;
use Buggregator\Trap\Server\Event\View\TextCache;
use Buggregator\Trap\Support\Json;

/**
 * One event: as plain text, a header line, then the text of its {@see EventViews}; or with `format: payload` as
 * the object of its fields and the payload the web UI gets, its bytes as {@see EventAssets}.
 *
 * @internal
 */
final class GetEvent implements RenamedTool
{
    /** Bytes of the JSON of a payload `format: payload` returns; a larger one is left out. */
    public const MAX_PAYLOAD_BYTES = 1024 * 1024;

    public function __construct(
        private readonly EventStore $store,
        private readonly TextCache $texts,
        private readonly EventViews $views,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'event_get';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('get_event', ['id' => 'uuid'], takes: ['id', 'max_length']);
    }

    #[\Override]
    public function title(): string
    {
        return 'Get event';
    }

    #[\Override]
    public function description(): string
    {
        return 'Shows one caught event in full. `format: text` (the default) gives plain text: the dumped value, the '
            . 'log record with its context, the exception with its stack trace, the mail with its headers and body, '
            . 'the HTTP request, or the profile with its top functions. Some event types have a text of their own, '
            . 'such as a Sentry event with its exception chain, code and context; the others are shown as the Trap '
            . 'console prints them. `format: payload` gives an object for code: the event fields, `summary`, '
            . '`fields`, the `payload` the web UI gets (left out as `payload_omitted` past 1 MiB of JSON) and '
            . '`assets`: attachments, uploaded files and raw bytes as URIs to read with `resources/read`, never '
            . 'the bytes. Take the UUID from `events_list`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'uuid' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'The UUID of the event, from `events_list` or `events_wait`.',
                ],
                'format' => [
                    'type' => 'string',
                    'enum' => ['text', 'payload'],
                    'default' => 'text',
                    'description' => '`text`: the event as text to read. `payload`: the event as the web UI gets it, '
                        . 'with its assets as URIs.',
                ],
                'max_length' => MaxLength::schema(
                    description: '`format: text` only: the most characters of the text; a longer text is cut with '
                        . 'a notice.',
                ),
            ],
            'required' => ['uuid'],
            'additionalProperties' => false,
        ];
    }

    /**
     * None: `format: text` returns text, which MCP allows no `outputSchema` for.
     */
    #[\Override]
    public function outputSchema(): ?array
    {
        return null;
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    #[\Override]
    public function call(array $arguments): string|ToolResult
    {
        $arguments = Arguments::sent($arguments, $this->inputSchema());
        /** @var mixed $uuid */
        $uuid = $arguments['uuid'] ?? null;
        \is_string($uuid) && $uuid !== '' or throw new \InvalidArgumentException('`uuid` must be a non-empty string.');
        $payload = Arguments::choice($arguments, 'format', ['text', 'payload']) === 'payload';
        $payload && isset($arguments['max_length']) and throw new \InvalidArgumentException(
            '`max_length` is of `format: text` only: `format: payload` cuts nothing.',
        );
        $maxLength = MaxLength::fromArguments($arguments);
        $record = $this->store->record($uuid) ?? throw ToolError::notFound(
            "No event with UUID `$uuid`: it may have been deleted. Call `events_list` for the current UUIDs.",
        );

        return $payload ? $this->payload($record) : $this->text($record, $maxLength);
    }

    /**
     * @param int<0, max> $maxLength
     */
    private function text(Record $record, int $maxLength): string
    {
        $event = $record->event;
        $state = \implode('', [
            // A key from a log context or a JSON body may hold line breaks or backticks: the header stays one line
            $event->replaceKey === null ? '' : \sprintf(
                ', updated in place by replace key `%s`',
                (string) \preg_replace('/[\x00-\x1F\x7F`]+/', ' ', $event->replaceKey),
            ),
            $event->sticky ? ', sticky' : '',
            $this->store->isPinned($event->uuid) ? ', pinned' : '',
        ]);
        $header = \sprintf(
            "%s event %s at %s, project %s%s\n%s\n\n",
            $event->type,
            $event->uuid,
            Time::format($event->timestamp),
            $event->projectKey(),
            $state,
            $this->texts->summary($record),
        );
        $headerLength = \mb_strlen($header);
        [$text, $length] = $this->texts->prefix($record, \max(0, $maxLength - $headerLength));

        return MaxLength::cut($header . $text, $maxLength, $headerLength + $length);
    }

    /**
     * @throws \JsonException
     */
    private function payload(Record $record): ToolResult
    {
        $event = $record->event;
        $result = [
            'uuid' => $event->uuid,
            'type' => $event->type,
            'project' => $event->projectKey(),
            'timestamp' => $event->timestamp,
            'is_pinned' => $this->store->isPinned($event->uuid),
        ];
        $event->sticky and $result['is_sticky'] = true;
        $event->replaceKey === null or $result['replace_key'] = $event->replaceKey;
        $result['summary'] = $this->texts->summary($record);
        $fields = $this->views->fields($event);
        // An empty array is encoded as a JSON list, not as an object
        $fields === [] or $result['fields'] = $fields;

        $json = EventAssets::linked($event, Json::encode($this->views->payload($event)));
        $size = \strlen($json);
        if ($size > self::MAX_PAYLOAD_BYTES) {
            $result['payload_omitted'] = ['reason' => 'too_large', 'size' => $size, 'limit' => self::MAX_PAYLOAD_BYTES];
        } else {
            // Decoded as objects: an empty object of the payload stays one, not a list
            /** @var mixed $decoded */
            $decoded = \json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
            /** @psalm-suppress MixedAssignment A payload is any JSON */
            $result['payload'] = $decoded === [] ? new \stdClass() : $decoded;
        }

        $assets = EventAssets::of($event);
        $assets === [] or $result['assets'] = $assets;

        return new ToolResult($result, EventAssets::links($assets));
    }
}
