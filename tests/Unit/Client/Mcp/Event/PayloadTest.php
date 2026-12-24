<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Event\Payload;
use Buggregator\Trap\Client\Mcp\Event\PayloadOmitted;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Payload::class)]
#[Covers(PayloadOmitted::class)]
#[Covers(Event::class)]
final class PayloadTest
{
    private const URI = 'buggregator://events/u1/assets/a1';
    private const EVENT = [
        'uuid' => 'u1',
        'type' => 'smtp',
        'project' => 'default',
        'timestamp' => 1765102242.5,
        'is_pinned' => false,
        'summary' => 'Order confirmed',
    ];
    private const ASSET = ['uri' => self::URI, 'name' => 'invoice.pdf', 'mime_type' => 'application/pdf', 'size' => 4];

    private FakeTransport $transport;

    public function eventReadByUuidKeepsItsPayload(): void
    {
        $mcp = $this->client(FakeTransport::tool(
            self::EVENT + ['payload' => ['subject' => 'Order confirmed', 'link' => self::URI], 'assets' => [self::ASSET]],
        ));

        $payload = $mcp->event('u1')->payload();

        Assert::same($payload->data, ['subject' => 'Order confirmed', 'link' => self::URI]);
        Assert::null($payload->omitted);
        Assert::count($payload->assets, 1);
        Assert::same(
            [$payload->assets[0]->uri, $payload->assets[0]->name, $payload->assets[0]->mimeType, $payload->assets[0]->size],
            [self::URI, 'invoice.pdf', 'application/pdf', 4],
        );
        Assert::count($this->transport->toolCalls(), 1);
    }

    public function eventOfALogLineKeepsItsPayload(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(['logs' => [[
                'source' => 'monolog',
                'id' => 'u1',
                'level' => 'error',
                'level_name' => 'ERROR',
                'body' => 'Order confirmed',
                'channel' => 'app',
                'service_name' => null,
                'trace_id' => null,
                'span_id' => null,
                'timestamp' => 1765102242.5,
                'project' => 'default',
                'attributes' => null,
            ]], 'cursor' => 'l.1:1', 'has_more' => false, 'total' => 1]),
            FakeTransport::tool(self::EVENT + ['payload' => ['message' => 'Order confirmed']]),
        );

        $payload = $mcp->logs()->page()->items[0]->event()?->payload();

        Assert::same($payload?->data, ['message' => 'Order confirmed']);
        Assert::same(\array_column($this->transport->toolCalls(), 'tool'), ['logs_list', 'event_get']);
    }

    public function listedEventReadsItsPayloadOnce(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(['events' => [self::EVENT + ['fields' => []]], 'cursor' => 'e.1:1', 'has_more' => false]),
            FakeTransport::tool(self::EVENT + ['payload' => ['subject' => 'Order confirmed']]),
        );
        [$event] = $mcp->events()->page()->items;

        $payload = $event->payload();
        $again = $event->payload();

        Assert::same($again, $payload);
        Assert::same([$payload->data, $payload->assets], [['subject' => 'Order confirmed'], []]);
        Assert::same(\array_slice($this->transport->toolCalls(), 1), [
            ['tool' => 'event_get', 'uuid' => 'u1', 'format' => 'payload'],
        ]);
    }

    public function pinnedEventKeepsItsPayloadUnderTheUuidItIsStoredUnder(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(self::EVENT + ['payload' => ['v' => 1]]),
            FakeTransport::tool(['uuid' => 'u0', 'is_pinned' => true]),
            FakeTransport::tool(['uuid' => 'u0', 'is_pinned' => false]),
        );
        $event = $mcp->event('u1');

        $pinned = $event->pin();
        $unpinned = $pinned->unpin();

        Assert::same([$pinned->uuid, $pinned->payload()->data, $unpinned->payload()->data], ['u0', ['v' => 1], ['v' => 1]]);
        Assert::same(\array_column($this->transport->toolCalls(), 'tool'), ['event_get', 'event_pin', 'event_pin']);
    }

    public function payloadTooLargeIsOmitted(): void
    {
        $mcp = $this->client(FakeTransport::tool(
            self::EVENT + ['payload_omitted' => ['reason' => 'too_large', 'size' => 13002342, 'limit' => 1048576], 'assets' => [self::ASSET]],
        ));

        $payload = $mcp->event('u1')->payload();

        Assert::null($payload->data);
        Assert::instanceOf($payload->omitted, PayloadOmitted::class);
        Assert::same([$payload->omitted->reason, $payload->omitted->size, $payload->omitted->limit], ['too_large', 13002342, 1048576]);
        Assert::count($payload->assets, 1);
    }

    public function emptyPayloadIsAnEmptyArray(): void
    {
        $mcp = $this->client(FakeTransport::tool(self::EVENT + ['payload' => []]));

        Assert::same($mcp->event('u1')->payload()->data, []);
    }

    public function answerWithoutPayloadOrOmittedIsAProtocolError(): never
    {
        $mcp = $this->client(FakeTransport::tool(self::EVENT));
        $event = $mcp->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`payload` and `payload_omitted`');

        $event->payload();
    }

    public function pinnedEventKeepsThePayloadReadBeforeIt(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(self::EVENT + ['payload' => ['v' => 1]]),
            FakeTransport::tool(['uuid' => 'u1', 'is_pinned' => true]),
        );
        $event = $mcp->event('u1');
        $payload = $event->payload();

        $pinned = $event->pin();

        Assert::same($pinned->payload(), $payload);
        Assert::same(\array_column($this->transport->toolCalls(), 'tool'), ['event_get', 'event_pin']);
    }

    public function answerWithPayloadAndOmittedIsAProtocolError(): never
    {
        $mcp = $this->client(FakeTransport::tool(
            self::EVENT + ['payload' => [], 'payload_omitted' => ['reason' => 'too_large', 'size' => 2, 'limit' => 1]],
        ));
        $event = $mcp->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`payload` and `payload_omitted`');

        $event->payload();
    }

    public function assetWithoutSizeIsAProtocolError(): never
    {
        $mcp = $this->client(FakeTransport::tool(
            self::EVENT + ['payload' => [], 'assets' => [['uri' => self::URI, 'name' => 'a', 'mime_type' => null]]],
        ));
        $event = $mcp->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`size` of an asset');

        $event->payload();
    }

    public function assetWithEmptyUriIsAProtocolError(): never
    {
        $mcp = $this->client(FakeTransport::tool(self::EVENT + ['payload' => [], 'assets' => [['uri' => ''] + self::ASSET]]));
        $event = $mcp->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('empty `uri`');

        $event->payload();
    }

    public function payloadOfEventGoneIsNotFound(): never
    {
        $mcp = $this->client(
            FakeTransport::tool(['events' => [self::EVENT], 'cursor' => 'e.1:1', 'has_more' => false]),
            FakeTransport::toolError('No event u1.', 'not_found'),
        );
        [$event] = $mcp->events()->page()->items;

        Expect::exception(NotFound::class);

        $event->payload();
    }

    /**
     * @param \Closure(Request): Response ...$answers After the handshake.
     */
    private function client(\Closure ...$answers): Mcp
    {
        $this->transport = new FakeTransport(...FakeTransport::handshake());
        $this->transport->push(...$answers);

        return Mcp::create(transport: $this->transport);
    }
}
