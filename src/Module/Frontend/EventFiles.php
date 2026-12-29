<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Http\ContentDisposition;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Server\Event\AssetFiles;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\View\EventAnswer;
use Buggregator\Trap\Server\Event\View\EventText;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Attribute\RegexpRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Trap's own reads of one event, as the MCP tool `event_get` gives them: its text, its object for code, and the bytes
 * of its assets by one route for every event type. An event replaced by its replace key is read by the UUID of the
 * event that replaced it too.
 *
 * @internal
 */
final class EventFiles
{
    public function __construct(
        private readonly EventStore $events,
        private readonly EventText $texts,
        private readonly EventAnswer $answers,
    ) {}

    /**
     * The path of an asset of an event.
     *
     * @return non-empty-string
     */
    public static function path(string $event, string $asset): string
    {
        return \sprintf('/api/event/%s/assets/%s', \rawurlencode($event), \rawurlencode($asset));
    }

    /**
     * The `max_length` of a text route.
     *
     * @return int<100, max>|null Null for a value that is no whole number, or below the least length.
     */
    public static function maxLength(string $value): ?int
    {
        $length = (int) $value;
        if (!\ctype_digit($value) || \strlen($value) >= 19 || $length < EventText::MIN_LENGTH) {
            return null;
        }

        /** @var int<100, max> Checked above */
        return $length;
    }

    /**
     * The event as text: a header line, its summary, then its text, as `event_get` gives it.
     *
     * @param string|null $max_length The most characters, the header included, from 100; a longer text is cut with a
     *        notice. 50 000 by default.
     */
    #[RegexpRoute(Method::Get, '#^api/event/(?<uuid>[a-f0-9-]++)/text$#i')]
    #[AssertSuccess(Method::Get, 'api/event/0145a0e0-0b1a-4e4a-9b1a/text?max_length=200', [
        'uuid' => '0145a0e0-0b1a-4e4a-9b1a',
        'max_length' => '200',
    ]),
        AssertFail(Method::Get, 'api/event/0145a0e0-0b1a-4e4a-9b1a/text/'),]
    public function text(string $uuid, #[QueryParam('max_length')] ?string $max_length = null): ResponseInterface
    {
        $maxLength = $max_length === null ? EventText::DEFAULT_LENGTH : self::maxLength($max_length);
        if ($maxLength === null) {
            return self::error(\sprintf('max_length: a whole number from %d', EventText::MIN_LENGTH), 400);
        }

        $record = $this->events->record($uuid);

        return $record === null ? self::notFound() : new Response(
            200,
            [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-cache',
            ],
            $this->texts->of($record, $maxLength),
        );
    }

    /**
     * The event as an object for code, as `event_get` with `format: payload` gives it: its fields, `summary`,
     * `fields`, the `payload` (left out as `payload_omitted` past 1 MiB of JSON) and `assets`, each with the path of
     * its bytes in `uri`. The links of the payload to its assets are these paths too.
     */
    #[RegexpRoute(Method::Get, '#^api/event/(?<uuid>[a-f0-9-]++)/payload$#i')]
    #[AssertSuccess(Method::Get, 'api/event/0145a0e0-0b1a-4e4a-9b1a/payload', ['uuid' => '0145a0e0-0b1a-4e4a-9b1a'])]
    public function payload(string $uuid): ResponseInterface
    {
        $record = $this->events->record($uuid);

        return $record === null ? self::notFound() : self::json(200, $this->answers->of($record, self::path(...)));
    }

    /**
     * The bytes of an asset of the event, as a download that runs nothing in the origin of the UI.
     *
     * @param non-empty-string $asset
     */
    #[RegexpRoute(Method::Get, '#^api/event/(?<uuid>[a-f0-9-]++)/assets/(?<asset>[A-Za-z0-9-]++)$#i')]
    #[AssertSuccess(Method::Get, 'api/event/0145a0e0-0b1a/assets/0145a0e0-0b1a', [
        'uuid' => '0145a0e0-0b1a',
        'asset' => '0145a0e0-0b1a',
    ]),
        AssertFail(Method::Get, 'api/event/0145a0e0-0b1a/assets/'),]
    public function asset(string $uuid, string $asset): ResponseInterface
    {
        $event = $this->events->get($uuid);
        if ($event === null) {
            return self::notFound();
        }

        $item = $event->assets[$asset] ?? null;
        $file = AssetFiles::file($item);
        if ($item === null || $file === null) {
            return self::error('The event has no such asset: GET /api/event/{uuid}/payload lists them.', 404);
        }

        // The emitter reads the body from its start; the other readers of the stream seek it themselves
        $stream = $file->getStream();
        $size = $stream->getSize() ?? $file->getSize();

        return new Response(
            200,
            [
                'Content-Type' => self::mediaType($file->getClientMediaType()),
                'Content-Disposition' => ContentDisposition::attachment(AssetFiles::name($item, $file, $asset)),
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => 'sandbox',
                'Cache-Control' => 'no-cache',
                ...($size === null ? [] : ['Content-Length' => $size]),
            ],
            $stream,
        );
    }

    /**
     * The media type the sender gave, else one that tells nothing: a header can't hold a line break, nor be empty.
     */
    private static function mediaType(?string $type): string
    {
        return $type !== null && \preg_match('~^[\x21-\x7E]+/[\x21-\x7E]+(?:;[\x20-\x7E]*)?$~D', $type) === 1
            ? $type
            : 'application/octet-stream';
    }

    private static function notFound(): ResponseInterface
    {
        return self::error('No such event: it may have been deleted. GET /api/events lists the current ones.', 404);
    }

    private static function error(string $message, int $code): ResponseInterface
    {
        return self::json($code, (new Error($message, $code))->jsonSerialize());
    }

    /**
     * @param array<non-empty-string, mixed> $body
     */
    private static function json(int $status, array $body): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'],
            Json::encode($body),
        );
    }
}
