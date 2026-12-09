<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\OldRoute;
use Buggregator\Trap\Module\Mcp\RenamedTool;
use Buggregator\Trap\Module\Mcp\View\EventViews;
use Buggregator\Trap\Module\Mcp\View\TextCache;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * An event as plain text: a header line, then the text of its {@see EventViews}.
 *
 * @internal
 */
final class GetEvent implements RenamedTool
{
    public function __construct(
        private readonly EventStore $store,
        private readonly TextCache $texts,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'event_get';
    }

    #[\Override]
    public function oldRoute(): OldRoute
    {
        return new OldRoute('get_event', ['id' => 'uuid']);
    }

    #[\Override]
    public function title(): string
    {
        return 'Get event';
    }

    #[\Override]
    public function description(): string
    {
        return 'Shows one caught event in full as plain text: the dumped value, the log record with its context, '
            . 'the exception with its stack trace, the mail with its headers and body, the HTTP request, or the profile '
            . 'with its top functions. Some event types have a text of their own, such as a Sentry event with its '
            . 'exception chain, code and context; the others are shown as the Trap console prints them. '
            . 'Take the UUID from `events_list`.';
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
                    'description' => 'The UUID of the event, from `events_list`.',
                ],
                'max_length' => MaxLength::schema(),
            ],
            'required' => ['uuid'],
            'additionalProperties' => false,
        ];
    }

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
    public function call(array $arguments): string
    {
        /** @var mixed $uuid */
        $uuid = $arguments['uuid'] ?? null;
        \is_string($uuid) && $uuid !== '' or throw new \InvalidArgumentException('`uuid` must be a non-empty string.');
        $maxLength = MaxLength::fromArguments($arguments);
        $record = $this->store->record($uuid) ?? throw new \InvalidArgumentException(
            "No event with UUID `$uuid`: it may have been deleted. Call `events_list` for the current UUIDs.",
        );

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
}
