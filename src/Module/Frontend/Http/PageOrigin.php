<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Http;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Keeps the events from the pages of the browser other than the UI: the UI API, the files of the events and the
 * WebSocket answer only the UI's own origin and clients that send no `Origin`. A WebSocket has no CORS at all,
 * and a simple POST needs no preflight: this check is the only boundary for them.
 *
 * A page without an origin is the sandboxed frame of an `html` event that runs the sender's scripts,
 * a `file://` or `data:` page.
 *
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class PageOrigin
{
    /**
     * The `403` for a page of another origin or of none, null for the UI and for a client other than a browser.
     */
    public static function refusal(ServerRequestInterface $request): ?ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');

        return match (true) {
            $origin === '' => null,
            $origin === 'null' => self::refuse(
                'origin_null',
                'not available to pages without an origin (sandboxed frames, file://)',
            ),
            self::isSameOrigin($request, $origin) => null,
            default => self::refuse('origin_foreign', 'not available to pages of another origin'),
        };
    }

    private static function isSameOrigin(ServerRequestInterface $request, string $origin): bool
    {
        // Set by the browser against the URL it opened: holds behind a proxy that rewrites the Host too.
        // `same-site` is another port of the same host, as a dev server on localhost:3000.
        $site = $request->getHeaderLine('Sec-Fetch-Site');
        if ($site !== '') {
            return $site === 'same-origin';
        }

        // No Sec-Fetch-Site to an origin neither secure nor loopback, as plain HTTP on a LAN or Docker IP.
        // A browser serializes both without a default port.
        $authority = \explode('://', $origin, 2)[1] ?? '';

        return $authority !== '' && \strcasecmp($authority, $request->getHeaderLine('Host')) === 0;
    }

    private static function refuse(string $code, string $error): ResponseInterface
    {
        return new Response(
            403,
            ['Content-Type' => 'application/json'],
            \sprintf('{"code":"%s","error":"%s"}', $code, $error),
        );
    }
}
