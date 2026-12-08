<?php

declare(strict_types=1);

namespace Buggregator\Trap\Server\Traffic\Dispatcher;

use Buggregator\Trap\Server\Handler\Http\Emitter as HttpEmitter;
use Buggregator\Trap\Server\Handler\Http\Handler\MiddlewareHandler;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Http\RequestHandler;
use Buggregator\Trap\Server\Handler\Pipeline;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame;
use Buggregator\Trap\Server\Traffic\Dispatcher;
use Buggregator\Trap\Server\Traffic\Parser;
use Buggregator\Trap\Server\Traffic\StreamClient;
use Buggregator\Trap\Support\Timer;
use Nyholm\Psr7\Response;

/**
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Http implements Dispatcher
{
    private readonly Parser\Http $parser;

    /**
     * Pipeline of {@see RequestHandler}.
     * @var Pipeline<RequestHandler, iterable<array-key, Frame>>
     */
    private readonly Pipeline $pipeline;

    /**
     * @param iterable<array-key, Middleware> $middlewares
     * @param array<array-key, RequestHandler> $handlers
     * @param bool $silentMode Don't emit Frames on dispatch if set to true.
     * @param int $maxBodySize A body larger than it in bytes, as sent or decoded, is answered with 413;
     *        values below 1 fall back to {@see Parser\Http::MAX_BODY_SIZE}.
     * @param float $discardSeconds Seconds a refused body is read for after the answer: a client may declare
     *        any length, or never stop sending.
     */
    public function __construct(
        iterable $middlewares = [],
        array $handlers = [],
        private readonly bool $silentMode = false,
        int $maxBodySize = Parser\Http::MAX_BODY_SIZE,
        private readonly float $discardSeconds = 2.0,
        ?Logger $logger = null,
    ) {
        // Init HTTP parser.
        $this->parser = new Parser\Http($maxBodySize);

        $handlers[] = new MiddlewareHandler($middlewares, $logger);

        // Build pipeline of handlers.
        $this->pipeline = Pipeline::build(
            $handlers,
            /** @see RequestHandler::handle() */
            'handle',
            static function (): never {
                throw new \LogicException('No handler found for request.');
            },
            'never',
        );
    }

    /**
     * @throws \Exception
     */
    #[\Override]
    public function dispatch(StreamClient $stream): iterable
    {
        try {
            $request = $this->parser->parseStream($stream);
        } catch (Parser\BodyTooLarge $e) {
            // Answered before any handler: a body must not reach them past the limit
            HttpEmitter::emit($stream, new Response(
                413,
                ['Content-Type' => 'text/plain', 'Connection' => 'close'],
                $e->getMessage() . ' The limit is set with TRAP_HTTP_MAX_BODY_SIZE.',
            ));
            // Closing the socket on unread data resets the connection: a client that sends the whole body before
            // it reads would lose the answer
            $this->discardBody($stream, $e->unread);
            $stream->disconnect();
            return;
        } catch (Parser\UnsupportedTransferCoding $e) {
            HttpEmitter::emit($stream, new Response(
                501,
                ['Content-Type' => 'text/plain', 'Connection' => 'close'],
                $e->getMessage(),
            ));
            // Refused before the body is read: what the client sends is dropped until it stops
            $this->discardBody($stream, null);
            $stream->disconnect();
            return;
        } catch (Parser\InvalidRequest $e) {
            HttpEmitter::emit($stream, new Response(
                400,
                ['Content-Type' => 'text/plain', 'Connection' => 'close'],
                $e->getMessage(),
            ));
            $this->discardBody($stream, $e->unread);
            $stream->disconnect();
            return;
        }

        $generator = ($this->pipeline)(
            $stream,
            $request->withAttribute('begin_at', $stream->getCreatedAt()),
        );

        if ($this->silentMode) {
            foreach ($generator as $frame) {
                unset($frame);
            }
        } else {
            yield from $generator;
        }
    }

    #[\Override]
    public function detect(string $data, float $silence): ?bool
    {
        if (!\str_contains($data, "\r\n")) {
            return null;
        }

        return \preg_match('/^(GET|POST|PUT|HEAD|OPTIONS|DELETE|PATCH|TRACE|CONNECT) \\S++ HTTP\\/1\\.\\d\\r$/m', $data) === 1;
    }

    /**
     * Reads and drops what the client still sends of a refused body, for {@see $discardSeconds} at most.
     *
     * @param int<0, max>|null $unread Bytes of the body left from the end of the headers; null until the client
     *        closes the connection.
     */
    private function discardBody(StreamClient $stream, ?int $unread): void
    {
        $timer = new Timer($this->discardSeconds);
        while ($unread !== 0 && !$stream->isFinished() && !$timer->isReady()) {
            if (!$stream->hasData()) {
                $stream->waitData($timer);
                continue;
            }

            // Only what has come: the iterator waits for more without the timer
            foreach ($stream->getIterator() as $chunk) {
                $unread === null or $unread = \max(0, $unread - \strlen($chunk));
                if ($unread === 0 || !$stream->hasData()) {
                    break;
                }
            }
        }
    }
}
