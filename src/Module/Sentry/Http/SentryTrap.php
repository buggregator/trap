<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Http;

use Buggregator\Trap\Module\Sentry\Frame;
use Buggregator\Trap\Module\Sentry\Http\SentryTrap\EnvelopeParser;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Profile\ProfileReceivers;
use Buggregator\Trap\Server\Proto\Frame as ProtoFrame;
use Buggregator\Trap\Support\Json;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 * @psalm-internal Buggregator\Trap
 *
 * @psalm-import-type SentryStoreMessage from Frame\SentryStore
 */
final class SentryTrap implements Middleware
{
    private const MAX_BODY_SIZE = 2 * 1024 * 1024;

    public function __construct(
        private readonly ?Logger $logger = null,
        private readonly ?ProfileReceivers $profiles = null,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request, callable $next): ResponseInterface
    {
        try {
            if ($this->isEnvelopeRequest($request)) {
                // The browser SDK posts from another origin and needs this header to read the answer.
                return $this->processEnvelope($request)
                    ->withHeader('Access-Control-Allow-Origin', '*');
            }

            if (\str_ends_with($request->getUri()->getPath(), '/store/')
                && (
                    $request->getHeaderLine('X-Buggregator-Event') === 'sentry'
                    || $request->hasHeader('X-Sentry-Auth')
                    || $request->getUri()->getUserInfo() === 'sentry'
                )
            ) {
                return $this->processStore($request);
            }

            $project = self::uiTestProject($request);
            if ($project !== null) {
                return $this->processStore($request, $project);
            }
        } catch (\Throwable $e) {
            $this->logger?->warning('Sentry: request rejected with 400: %s', $e->getMessage());
            return new Response(400);
        }

        return $next($request);
    }

    /**
     * The project of the `X-Buggregator-Project` header; null for the default one.
     */
    private static function project(ServerRequestInterface $request): ?string
    {
        $project = \trim($request->getHeaderLine('X-Buggregator-Project'));
        return $project === '' ? null : $project;
    }

    /**
     * The project of the test event the web UI sends from its own page to `POST /api/{project}/store/`, with no
     * header of a Sentry SDK; null for another request.
     */
    private static function uiTestProject(ServerRequestInterface $request): ?string
    {
        if ($request->getMethod() !== 'POST'
            || $request->getHeaderLine('Sec-Fetch-Site') !== 'same-origin'
            || \preg_match('#^/api/([^/]++)/store/$#', $request->getUri()->getPath(), $m) !== 1
        ) {
            return null;
        }

        $project = \trim(\rawurldecode($m[1]));

        return $project === '' ? null : $project;
    }

    private function isEnvelopeRequest(ServerRequestInterface $request): bool
    {
        if ($request->getMethod() !== 'POST'
            || !\str_contains($request->getUri()->getPath(), '/envelope/')
        ) {
            return false;
        }

        $mediaType = \strtolower(\trim(\explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));

        // The browser SDK sends `text/plain` to skip the CORS preflight, and no type at all
        // when an item is binary.
        return $mediaType === 'application/x-sentry-envelope'
            || $mediaType === 'text/plain'
            || $mediaType === '';
    }

    /**
     * @return Response
     * @throws \Throwable
     */
    private function processEnvelope(ServerRequestInterface $request): ResponseInterface
    {
        $size = $request->getBody()->getSize();
        if ($size === null || $size > self::MAX_BODY_SIZE) {
            $this->logger?->warning('Sentry: envelope rejected with 413: the body is too large.');
            return new Response(413);
        }

        $request->getBody()->rewind();

        /** @var mixed $time */
        $time = $request->getAttribute('begin_at');
        $time = $time instanceof \DateTimeImmutable ? $time : new \DateTimeImmutable();

        try {
            $frame = EnvelopeParser::parse($request->getBody(), $time, self::project($request));
        } catch (\Throwable $e) {
            $this->logger?->warning('Sentry: envelope dropped, parsing failed: %s', $e->getMessage());
            return new Response(200);
        }

        [$frame, $profiles] = $this->takeProfiles($frame);
        \Fiber::suspend($frame);
        foreach ($profiles as $profile) {
            $profile = $this->buildProfile($profile, $time);
            $profile === null or \Fiber::suspend($profile);
        }

        return new Response(200);
    }

    /**
     * Takes the `profile` items out of the envelope when a module builds them; otherwise they stay unread in it.
     *
     * @return array{Frame\SentryEnvelope, list<array>} The envelope without them, and their payloads.
     */
    private function takeProfiles(Frame\SentryEnvelope $envelope): array
    {
        if ($this->profiles?->accepts(ProfileReceivers::SENTRY) !== true) {
            return [$envelope, []];
        }

        $items = [];
        $profiles = [];
        foreach ($envelope->items as $item) {
            if (($item->headers['type'] ?? null) !== 'profile') {
                $items[] = $item;
            } elseif (\is_array($item->payload)) {
                $profiles[] = $item->payload;
            }
        }

        return $profiles === []
            ? [$envelope, []]
            : [new Frame\SentryEnvelope($envelope->headers, $items, $envelope->time, $envelope->project), $profiles];
    }

    /**
     * A profile that can't be built is dropped: its transaction is in the envelope already.
     */
    private function buildProfile(array $profile, \DateTimeImmutable $time): ?ProtoFrame
    {
        \assert($this->profiles !== null);
        try {
            return $this->profiles->receive(ProfileReceivers::SENTRY, $profile, $time);
        } catch (\Throwable $e) {
            $this->logger?->warning('Sentry: profile dropped: %s', $e->getMessage());
            return null;
        }
    }

    /**
     * @param string|null $project The project of the event; of the `X-Buggregator-Project` header when null.
     */
    private function processStore(ServerRequestInterface $request, ?string $project = null): ResponseInterface
    {
        $size = $request->getBody()->getSize();
        if ($size === null || $size > self::MAX_BODY_SIZE) {
            $this->logger?->warning('Sentry: event rejected with 413: the body is too large.');
            return new Response(413);
        }
        // A non-finite number like `1e999` would fail the encoding of the frame
        /** @var SentryStoreMessage $payload */
        $payload = Json::finite(\json_decode((string) $request->getBody(), true, 96, \JSON_THROW_ON_ERROR));

        /** @psalm-suppress MixedAssignment */
        $time = $request->getAttribute('begin_at');
        $time = $time instanceof \DateTimeImmutable ? $time : new \DateTimeImmutable();

        \Fiber::suspend(
            new Frame\SentryStore(
                message: $payload,
                time: $time,
                project: $project ?? self::project($request),
            ),
        );

        return new Response(200);
    }
}
