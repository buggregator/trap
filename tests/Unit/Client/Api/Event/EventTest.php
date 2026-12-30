<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Event::class)]
final class EventTest
{
    private const PAYLOAD = [
        'uuid' => 'u1',
        'type' => 'smtp',
        'project' => 'shop',
        'timestamp' => 1765102242,
        'is_pinned' => true,
        'is_sticky' => true,
        'replace_key' => 'order-42',
        'summary' => 'Order confirmed',
        'fields' => ['to' => ['ann@example.com']],
        'payload' => ['subject' => 'Order confirmed'],
    ];

    private FakeTransport $transport;

    public function eventReadsThePayloadByUuid(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD));

        $event = $api->event('u1');

        Assert::same($this->transport->calls(), [
            ['method' => 'GET', 'path' => '/api/event/u1/payload', 'query' => [], 'body' => null],
        ]);
        Assert::same(
            [$event->uuid, $event->type, $event->project, $event->timestamp, $event->isPinned, $event->isSticky],
            ['u1', 'smtp', 'shop', 1765102242.0, true, true],
        );
        Assert::same([$event->replaceKey, $event->summary, $event->fields, $event->text], [
            'order-42',
            'Order confirmed',
            ['to' => ['ann@example.com']],
            null,
        ]);
    }

    public function absentFieldsMapToEmptyValues(): void
    {
        $api = $this->client(FakeTransport::json(
            ['uuid' => 'u2', 'type' => 'var-dump', 'project' => 'default', 'timestamp' => 1.5, 'is_pinned' => false, 'summary' => 'x', 'payload' => []],
        ));

        $event = $api->event('u2');

        Assert::same([$event->isSticky, $event->replaceKey, $event->fields], [false, null, []]);
    }

    #[DataSet(['uuid'], 'uuid')]
    #[DataSet(['type'], 'type')]
    public function eventWithAnEmptyIdIsAProtocolError(string $key): never
    {
        $api = $this->client(FakeTransport::json([$key => ''] + self::PAYLOAD));

        Expect::exception(ProtocolError::class)->withMessageContaining('empty `uuid` or `type`');

        $api->event('u1');
    }

    public function eventOfAnEmptyUuidIsRefused(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('must not be empty');

        Api::create(transport: new FakeTransport())->event('');
    }

    public function eventOfNoStoredUuidIsNotFound(): never
    {
        $api = $this->client(FakeTransport::error(404, 'No event u9.', 'not_found'));

        Expect::exception(NotFound::class)->withMessageContaining('`GET /api/event/u9/payload` failed: No event u9.');

        $api->event('u9');
    }

    public function findEventIsNullForNoStoredUuid(): void
    {
        $api = $this->client(FakeTransport::error(404, 'No event u9.', 'not_found'));

        Assert::null($api->findEvent('u9'));
    }

    public function readGetsTheTextOncePerLength(): void
    {
        $api = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::text("smtp event u1 at ...\nOrder confirmed\n\nbody"),
            FakeTransport::text('short'),
        );
        $event = $api->event('u1');

        $text = $event->read();
        $again = $event->read();
        $short = $event->read(100);

        Assert::same($text, "smtp event u1 at ...\nOrder confirmed\n\nbody");
        Assert::same($again, $text);
        Assert::same($short, 'short');
        Assert::same(\array_slice($this->transport->calls(), 1), [
            ['method' => 'GET', 'path' => '/api/event/u1/text', 'query' => ['max_length' => '50000'], 'body' => null],
            ['method' => 'GET', 'path' => '/api/event/u1/text', 'query' => ['max_length' => '100'], 'body' => null],
        ]);
    }

    public function readRefusesALengthBelowOneHundred(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD))->event('u1');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('maxLength');

        $event->read(99);
    }

    public function readOfEventGoneIsNotFound(): never
    {
        $event = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::error(404, 'No event u1.', 'not_found'),
        )->event('u1');

        Expect::exception(NotFound::class);

        $event->read();
    }

    public function listedTextLeavesOutTheHeaderLine(): void
    {
        $api = $this->client(
            FakeTransport::page([['fields' => []] + self::PAYLOAD], 'e.1:1'),
            FakeTransport::text("smtp event u1 at ...\nOrder confirmed\n\nbody\nmore"),
        );

        [$event] = $api->events()->withText(300)->page()->items;

        Assert::same($event->text, "Order confirmed\n\nbody\nmore");
        Assert::same($this->transport->calls()[1]['query'], ['max_length' => '300']);
    }

    public function pinReturnsTheEventAsTheServerKeepsIt(): void
    {
        $api = $this->client(
            FakeTransport::json(['is_pinned' => false] + self::PAYLOAD),
            FakeTransport::json(['uuid' => 'u1-new', 'is_pinned' => true]),
            FakeTransport::json(['uuid' => 'u1-new', 'is_pinned' => false]),
        );
        $event = $api->event('u1');

        $pinned = $event->pin();
        $unpinned = $pinned->unpin();

        Assert::false($event->isPinned);
        Assert::same(
            [$pinned->uuid, $pinned->isPinned, $pinned->summary, $pinned->type, $pinned->project, $pinned->timestamp],
            ['u1-new', true, 'Order confirmed', 'smtp', 'shop', 1765102242.0],
        );
        Assert::same(
            [$pinned->isSticky, $pinned->replaceKey, $pinned->fields, $pinned->text],
            [true, 'order-42', ['to' => ['ann@example.com']], null],
        );
        Assert::false($unpinned->isPinned);
        Assert::same(\array_slice($this->transport->calls(), 1), [
            ['method' => 'POST', 'path' => '/api/event/u1/pin', 'query' => [], 'body' => null],
            ['method' => 'DELETE', 'path' => '/api/event/u1-new/pin', 'query' => [], 'body' => null],
        ]);
    }

    public function pinAnswerOfAnEmptyUuidKeepsTheUuid(): void
    {
        $api = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::json(['uuid' => '', 'is_pinned' => true]),
        );

        Assert::same($api->event('u1')->pin()->uuid, 'u1');
    }

    public function pinAnswerWithoutPinStateIsAProtocolError(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['uuid' => 'u1']))->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`is_pinned` of the answer of `POST /api/event/u1/pin`');

        $event->pin();
    }

    public function deleteSendsTheDeleteOfTheEvent(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 1]));

        $api->event('u1')->delete();

        Assert::same($this->transport->calls()[1], ['method' => 'DELETE', 'path' => '/api/event/u1', 'query' => [], 'body' => null]);
    }

    public function deleteThatDeletedNothingIsNotFound(): void
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 0]))->event('u1');

        try {
            $event->delete();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same(
                [$notFound->method, $notFound->path, $notFound->parameters, $notFound->kind, $notFound->status],
                ['DELETE', '/api/event/u1', [], NotFound::NOT_FOUND, 200],
            );
            Assert::same($notFound->getMessage(), '`DELETE /api/event/u1` found no event of the UUID.');
        }
    }

    public function deleteOfEventGoneIsNotFound(): never
    {
        $event = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::error(404, 'No event u1.', 'not_found'),
        )->event('u1');

        Expect::exception(NotFound::class);

        $event->delete();
    }

    public function deleteAnswerWithoutCountIsAProtocolError(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json([]))->event('u1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`deleted` of the answer of `DELETE /api/event/u1`');

        $event->delete();
    }

    public function pathEncodesTheUuid(): void
    {
        Assert::same(Event::path('a/b c'), '/api/event/a%2Fb%20c');
        Assert::same(Event::path('u1', '/pin'), '/api/event/u1/pin');
    }

    public function modelsCallWithTheTimeoutOfTheirClient(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 1]));

        $api->withTimeout(30.0)->event('u1')->delete();

        Assert::same($this->transport->requests[2]->timeout, 30.0);
    }

    public function dumpShowsTheDataOnly(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD));

        $dump = $api->event('u1')->__debugInfo();

        Assert::same($dump, [
            'uuid' => 'u1',
            'type' => 'smtp',
            'project' => 'shop',
            'timestamp' => 1765102242.0,
            'isPinned' => true,
            'isSticky' => true,
            'replaceKey' => 'order-42',
            'summary' => 'Order confirmed',
            'fields' => ['to' => ['ann@example.com']],
            'text' => null,
        ]);
    }

    private function client(Response ...$answers): Api
    {
        $this->transport = new FakeTransport(FakeTransport::settings(), ...$answers);

        return Api::create(transport: $this->transport);
    }
}
