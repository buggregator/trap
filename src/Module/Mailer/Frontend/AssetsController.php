<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mailer\Frontend;

use Buggregator\Trap\Module\Frontend\Http\ContentDisposition;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\EmbeddedFile;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\RegexpRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Logger;
use Nyholm\Psr7\Response;

/**
 * @internal
 */
final class AssetsController
{
    /**
     * Content of a caught email opened by its URL runs in an origin of its own, not as a page of the UI:
     * no script, no access to the UI API and the debugger.
     */
    private const SANDBOX = 'sandbox';

    public function __construct(
        private readonly Logger $logger,
        private readonly EventStore $eventsStorage,
    ) {}

    /**
     * @param non-empty-string $eventId
     */
    #[RegexpRoute(Method::Get, '#^api/smtp/(?<eventId>[a-f0-9-]++)/html#')]
    #[AssertSuccess(Method::Get, 'api/smtp/0145a0e0-0b1a-4e4a-9b1a/html', ['eventId' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertSuccess(Method::Get, 'api/smtp/0145a0e0-0b1a-4e4a-9b1a/html/', ['eventId' => '0145a0e0-0b1a-4e4a-9b1a']),
        AssertFail(Method::Get, 'api/smtp/foo-bar-baz/html')]
    public function smtpHtml(string $eventId): ?Response
    {
        // Find event
        $event = $this->eventsStorage->get($eventId);

        // Another event may have an `html` field too, as the context of a log record
        if ($event === null || $event->type !== 'smtp') {
            $this->logger->debug('Get HTML for event `%s`. Event not found.', $eventId);
            return null;
        }

        /** @var string $html */
        $html = \is_array($event->payload) ? $event->payload['html'] ?? '' : '';

        return new Response(
            200,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Security-Policy' => self::SANDBOX,
                'Cache-Control' => 'no-cache',
            ],
            $html,
        );
    }

    /**
     * @param non-empty-string $eventId
     * @param non-empty-string $attachId
     */
    #[RegexpRoute(Method::Get, '#^api/smtp/attachments/(?<eventId>[a-f0-9-]++)/(?<attachId>[a-f0-9-]++)$#')]
    #[AssertSuccess(
        Method::Get,
        'api/smtp/attachments/0145a0e0-0b1a-4e4a-9b1a/0145a0e0-0b1a-4e4a-9b1a',
        ['eventId' => '0145a0e0-0b1a-4e4a-9b1a', 'attachId' => '0145a0e0-0b1a-4e4a-9b1a'],
    ),
        AssertFail(Method::Get, 'api/smtp/0145a0e0-0b1a-4e4a-9b1a/attachment/0145a0e0-0b1a-4e4a-9b1a'),
        AssertFail(Method::Get, 'api/smtp/attachments/0145a0e0-0b1a-4e4a-9b1a/0145a0e0ZZZZzzzz')]
    public function attachment(string $eventId, string $attachId): ?Response
    {
        // Find event
        $event = $this->eventsStorage->get($eventId);

        if ($event === null) {
            $this->logger->debug('Get attachment `%s` for event `%s`. Event not found.', $attachId, $eventId);
            return null;
        }

        // Find attachment; other events have files too, as the bytes of binary data: their own routes serve them
        $attachment = $event->type === 'smtp' ? $event->assets[$attachId] ?? null : null;

        if ($attachment instanceof AttachedFile) {
            return new Response(
                200,
                [
                    'Content-Type' => $attachment->file->getClientMediaType(),
                    'Content-Disposition' => ContentDisposition::attachment($attachment->file->getClientFilename()),
                    'Content-Length' => (string) $attachment->file->getSize(),
                    'Cache-Control' => 'no-cache',
                ],
                $attachment->file->getStream(),
            );
        }

        if ($attachment instanceof EmbeddedFile) {
            return new Response(
                200,
                [
                    'Content-Type' => $attachment->file->getClientMediaType(),
                    'Content-Length' => (string) $attachment->file->getSize(),
                    'Content-Security-Policy' => self::SANDBOX,
                    'Cache-Control' => 'no-cache',
                ],
                $attachment->file->getStream(),
            );
        }

        $this->logger->debug('Get attachment `%s` for event `%s`. Attached file not found.', $attachId, $eventId);
        return null;
    }
}
