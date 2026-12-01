<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\View\EventViews;
use Buggregator\Trap\Module\Mcp\View\TextCache;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * An event as plain text: a header line, then the text of its {@see EventViews}.
 *
 * @internal
 */
final class GetEvent implements Tool
{
    public function __construct(
        private readonly EventStore $store,
        private readonly TextCache $texts,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'get_event';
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
            . 'Take the ID from `list_events`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'string',
                    'description' => 'The event ID from `list_events`.',
                ],
                'max_length' => MaxLength::schema(),
            ],
            'required' => ['id'],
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
        /** @var mixed $id */
        $id = $arguments['id'] ?? null;
        \is_string($id) && $id !== '' or throw new \InvalidArgumentException('`id` must be a non-empty string.');
        $maxLength = MaxLength::fromArguments($arguments);
        $record = $this->store->record($id) ?? throw new \InvalidArgumentException(
            "No event with ID `$id`: it may have been deleted. Call `list_events` for the current IDs.",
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
