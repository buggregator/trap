<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Event\Payload;
use Buggregator\Trap\Client\Api\Event\PayloadOmitted;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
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
    private const URI = '/api/event/e1/assets/a1';
    private const EVENT = [
        'uuid' => 'e1',
        'type' => 'smtp',
        'project' => 'default',
        'timestamp' => 1765102242.5,
        'is_pinned' => false,
        'summary' => 'Order confirmed',
    ];
    private const ASSET = ['uri' => self::URI, 'name' => 'invoice.pdf', 'mime_type' => 'application/pdf', 'size' => 4];
    private const PAYLOAD_CALL = ['method' => 'GET', 'path' => '/api/event/e1/payload', 'query' => [], 'body' => null];

    private FakeTransport $transport;

    public function eventReadByUuidKeepsItsPayload(): void
    {
        $api = $this->client(FakeTransport::json(
            self::EVENT + ['payload' => ['subject' => 'Order confirmed', 'link' => self::URI], 'assets' => [self::ASSET]],
        ));

        $payload = $api->event('e1')->payload();

        Assert::same($payload->data, ['subject' => 'Order confirmed', 'link' => self::URI]);
        Assert::null($payload->omitted);
        Assert::count($payload->assets, 1);
        Assert::same(
            [$payload->assets[0]->uri, $payload->assets[0]->name, $payload->assets[0]->mimeType, $payload->assets[0]->size],
            [self::URI, 'invoice.pdf', 'application/pdf', 4],
        );
        Assert::same($this->transport->calls(), [self::PAYLOAD_CALL]);
    }

    public function eventOfALogLineKeepsItsPayload(): void
    {
        $api = $this->client(
            FakeTransport::page([[
                'source' => 'monolog',
                'id' => 'e1',
                'level' => 'error',
                'level_name' => 'ERROR',
                'body' => 'Order confirmed',
                'channel' => 'app',
                'service_name' => null,
                'trace_id' => null,
                'span_id' => null,
                'time' => 1765102242.5,
                'project' => 'default',
                'attributes' => null,
            ]], 'l.1:1', meta: ['total' => 1]),
            FakeTransport::json(self::EVENT + ['payload' => ['message' => 'Order confirmed']]),
        );

        $payload = $api->logs()->page()->items[0]->event()?->payload();

        Assert::same($payload?->data, ['message' => 'Order confirmed']);
        Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/logs', '/api/event/e1/payload']);
    }

    public function listedEventReadsItsPayloadOnce(): void
    {
        $api = $this->client(
            FakeTransport::page([self::EVENT + ['fields' => []]], 'e.1:1'),
            FakeTransport::json(self::EVENT + ['payload' => ['subject' => 'Order confirmed']]),
        );
        [$event] = $api->events()->page()->items;

        $payload = $event->payload();
        $again = $event->payload();

        Assert::same($again, $payload);
        Assert::same([$payload->data, $payload->assets], [['subject' => 'Order confirmed'], []]);
        Assert::same(\array_slice($this->transport->calls(), 1), [self::PAYLOAD_CALL]);
    }

    public function pinnedEventKeepsItsPayloadUnderTheUuidItIsStoredUnder(): void
    {
        $api = $this->client(
            FakeTransport::json(self::EVENT + ['payload' => ['v' => 1]]),
            FakeTransport::json(['uuid' => 'e0', 'is_pinned' => true]),
            FakeTransport::json(['uuid' => 'e0', 'is_pinned' => false]),
        );
        $event = $api->event('e1');

        $pinned = $event->pin();
        $unpinned = $pinned->unpin();

        Assert::same([$pinned->uuid, $pinned->payload()->data, $unpinned->payload()->data], ['e0', ['v' => 1], ['v' => 1]]);
        Assert::same(\array_column($this->transport->calls(), 'path'), ['/api/event/e1/payload', '/api/event/e1/pin', '/api/event/e0/pin']);
    }

    public function payloadTooLargeIsOmitted(): void
    {
        $api = $this->client(FakeTransport::json(
            self::EVENT + ['payload_omitted' => ['reason' => 'too_large', 'size' => 13002342, 'limit' => 1048576], 'assets' => [self::ASSET]],
        ));

        $payload = $api->event('e1')->payload();

        Assert::null($payload->data);
        Assert::instanceOf($payload->omitted, PayloadOmitted::class);
        Assert::same([$payload->omitted->reason, $payload->omitted->size, $payload->omitted->limit], ['too_large', 13002342, 1048576]);
        Assert::count($payload->assets, 1);
    }

    public function omittedWithoutLimitIsAProtocolError(): never
    {
        $event = $this->client(FakeTransport::json(
            self::EVENT + ['payload_omitted' => ['reason' => 'too_large', 'size' => 2]],
        ))->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`limit` of `payload_omitted`');

        $event->payload();
    }

    public function emptyPayloadIsAnEmptyArray(): void
    {
        $api = $this->client(FakeTransport::json(self::EVENT + ['payload' => []]));

        Assert::same($api->event('e1')->payload()->data, []);
    }

    public function answerWithoutPayloadOrOmittedIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::json(self::EVENT));
        $event = $api->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`payload` and `payload_omitted`');

        $event->payload();
    }

    public function pinnedEventKeepsThePayloadReadBeforeIt(): void
    {
        $api = $this->client(
            FakeTransport::json(self::EVENT + ['payload' => ['v' => 1]]),
            FakeTransport::json(['uuid' => 'e1', 'is_pinned' => true]),
        );
        $event = $api->event('e1');
        $payload = $event->payload();

        $pinned = $event->pin();

        Assert::same($pinned->payload(), $payload);
        Assert::same(\array_column($this->transport->calls(), 'method'), ['GET', 'POST']);
    }

    public function answerWithPayloadAndOmittedIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::json(
            self::EVENT + ['payload' => [], 'payload_omitted' => ['reason' => 'too_large', 'size' => 2, 'limit' => 1]],
        ));
        $event = $api->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`payload` and `payload_omitted`');

        $event->payload();
    }

    public function assetWithoutSizeIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::json(
            self::EVENT + ['payload' => [], 'assets' => [['uri' => self::URI, 'name' => 'a', 'mime_type' => null]]],
        ));
        $event = $api->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`size` of an asset');

        $event->payload();
    }

    public function assetWithEmptyUriIsAProtocolError(): never
    {
        $api = $this->client(FakeTransport::json(self::EVENT + ['payload' => [], 'assets' => [['uri' => ''] + self::ASSET]]));
        $event = $api->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('no path as its `uri`');

        $event->payload();
    }

    public function payloadOfEventGoneIsNotFound(): never
    {
        $api = $this->client(
            FakeTransport::page([self::EVENT], 'e.1:1'),
            FakeTransport::error(404, 'No event e1.', 'not_found'),
        );
        [$event] = $api->events()->page()->items;

        Expect::exception(NotFound::class)->withMessageContaining('`GET /api/event/e1/payload` failed');

        $event->payload();
    }

    private function client(Response ...$answers): Api
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), ...$answers);

        return Api::create(transport: $this->transport);
    }
}
