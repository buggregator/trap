<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Event;

use Buggregator\Trap\Client\Api;
use Buggregator\Trap\Client\Api\Event\Event;
use Buggregator\Trap\Client\Api\Exception\NotFound;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Internal\Check;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Api\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Event::class)]
#[Covers(Check::class)]
final class EventTest
{
    private const PAYLOAD = [
        'uuid' => 'e1',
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

        $event = $api->event('e1');

        Assert::same($this->transport->calls(), [
            ['method' => 'GET', 'path' => '/api/event/e1/payload', 'query' => [], 'body' => null],
        ]);
        Assert::same(
            [$event->uuid, $event->type, $event->project, $event->timestamp, $event->isPinned, $event->isSticky],
            ['e1', 'smtp', 'shop', 1765102242.0, true, true],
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
            ['uuid' => 'e2', 'type' => 'var-dump', 'project' => 'default', 'timestamp' => 1.5, 'is_pinned' => false, 'summary' => 'x', 'payload' => []],
        ));

        $event = $api->event('e2');

        Assert::same([$event->isSticky, $event->replaceKey, $event->fields], [false, null, []]);
    }

    #[DataSet(['uuid'], 'uuid')]
    #[DataSet(['type'], 'type')]
    public function eventWithAnEmptyIdIsAProtocolError(string $key): never
    {
        $api = $this->client(FakeTransport::json([$key => ''] + self::PAYLOAD));

        Expect::exception(ProtocolError::class)->withMessageContaining('empty `uuid` or `type`');

        $api->event('e1');
    }

    public function eventOfAnEmptyUuidIsRefused(): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('must not be empty');

        Api::create(transport: new FakeTransport())->event('');
    }

    public function eventOfNoStoredUuidIsNotFound(): never
    {
        $api = $this->client(FakeTransport::error(404, 'No event e9.', 'not_found'));

        Expect::exception(NotFound::class)->withMessageContaining('`GET /api/event/e9/payload` failed: No event e9.');

        $api->event('e9');
    }

    public function eventOfAUuidOfAllHexDigitsIsRead(): void
    {
        $uuid = '0123456789abcdef-0198c2d4-7a54';
        $api = $this->client(FakeTransport::json(['uuid' => $uuid] + self::PAYLOAD));

        Assert::same($api->event($uuid)->uuid, $uuid);
        Assert::same($this->transport->calls()[0]['path'], "/api/event/{$uuid}/payload");
    }

    #[DataSet(['E1'], 'upper case')]
    #[DataSet(['g1'], 'letter after f')]
    #[DataSet(['xe1'], 'text before')]
    #[DataSet(['e1x'], 'text after')]
    #[DataSet(['e1/pin'], 'another route')]
    #[DataSet(['e 1'], 'space')]
    public function eventOfAUuidOtherThanLowerCaseHexIsNotFoundWithoutARequest(string $uuid): void
    {
        $this->transport = new FakeTransport();

        try {
            Api::create(transport: $this->transport)->event($uuid);
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same(
                [$notFound->method, $notFound->path, $notFound->parameters, $notFound->kind, $notFound->status],
                ['GET', Event::path($uuid, '/payload'), [], NotFound::NOT_FOUND, 404],
            );
            Assert::same(
                $notFound->getMessage(),
                "No event of the UUID `{$uuid}`: the UUID of an event is lower-case hex digits and dashes.",
            );
        }
        Assert::same($this->transport->requests, []);
    }

    public function findEventIsNullForNoStoredUuid(): void
    {
        $api = $this->client(FakeTransport::error(404, 'No event e9.', 'not_found'));

        Assert::null($api->findEvent('e9'));
    }

    public function readGetsTheTextOncePerLength(): void
    {
        $api = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::text("smtp event e1 at ...\nOrder confirmed\n\nbody"),
            FakeTransport::text('short'),
        );
        $event = $api->event('e1');

        $text = $event->read();
        $again = $event->read();
        $short = $event->read(100);

        Assert::same($text, "smtp event e1 at ...\nOrder confirmed\n\nbody");
        Assert::same($again, $text);
        Assert::same($short, 'short');
        Assert::same(\array_slice($this->transport->calls(), 1), [
            ['method' => 'GET', 'path' => '/api/event/e1/text', 'query' => ['max_length' => '50000'], 'body' => null],
            ['method' => 'GET', 'path' => '/api/event/e1/text', 'query' => ['max_length' => '100'], 'body' => null],
        ]);
    }

    public function readRefusesALengthBelowOneHundred(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD))->event('e1');

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('maxLength');

        $event->read(99);
    }

    public function readTakesALengthUpToTheLargestNumberOfTheRoutes(): void
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::text('all'))->event('e1');

        Assert::same($event->read(Check::MAX_NUMBER), 'all');
        Assert::same($this->transport->calls()[1]['query'], ['max_length' => '999999999999999999']);

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('maxLength');

        $event->read(Check::MAX_NUMBER + 1);
    }

    public function readOfEventGoneIsNotFound(): never
    {
        $event = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::error(404, 'No event e1.', 'not_found'),
        )->event('e1');

        Expect::exception(NotFound::class);

        $event->read();
    }

    public function listedTextLeavesOutTheHeaderLine(): void
    {
        $api = $this->client(
            FakeTransport::page([['fields' => []] + self::PAYLOAD], 'e.1:1'),
            FakeTransport::text("smtp event e1 at ...\nOrder confirmed\n\nbody\nmore"),
        );

        [$event] = $api->events()->withText(300)->page()->items;

        Assert::same($event->text, "Order confirmed\n\nbody\nmore");
        Assert::same($this->transport->calls()[1]['query'], ['max_length' => '300']);
    }

    public function pinReturnsTheEventAsTheServerKeepsIt(): void
    {
        $api = $this->client(
            FakeTransport::json(['is_pinned' => false] + self::PAYLOAD),
            FakeTransport::json(['uuid' => 'e1-new', 'is_pinned' => true]),
            FakeTransport::json(['uuid' => 'e1-new', 'is_pinned' => false]),
        );
        $event = $api->event('e1');

        $pinned = $event->pin();
        $unpinned = $pinned->unpin();

        Assert::false($event->isPinned);
        Assert::same(
            [$pinned->uuid, $pinned->isPinned, $pinned->summary, $pinned->type, $pinned->project, $pinned->timestamp],
            ['e1-new', true, 'Order confirmed', 'smtp', 'shop', 1765102242.0],
        );
        Assert::same(
            [$pinned->isSticky, $pinned->replaceKey, $pinned->fields, $pinned->text],
            [true, 'order-42', ['to' => ['ann@example.com']], null],
        );
        Assert::false($unpinned->isPinned);
        Assert::same(\array_slice($this->transport->calls(), 1), [
            ['method' => 'POST', 'path' => '/api/event/e1/pin', 'query' => [], 'body' => null],
            ['method' => 'DELETE', 'path' => '/api/event/e1-new/pin', 'query' => [], 'body' => null],
        ]);
    }

    public function pinAnswerOfAnEmptyUuidKeepsTheUuid(): void
    {
        $api = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::json(['uuid' => '', 'is_pinned' => true]),
        );

        Assert::same($api->event('e1')->pin()->uuid, 'e1');
    }

    public function pinAnswerWithoutPinStateIsAProtocolError(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['uuid' => 'e1']))->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`is_pinned` of the answer of `POST /api/event/e1/pin`');

        $event->pin();
    }

    public function deleteSendsTheDeleteOfTheEvent(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 1]));

        $api->event('e1')->delete();

        Assert::same($this->transport->calls()[1], ['method' => 'DELETE', 'path' => '/api/event/e1', 'query' => [], 'body' => null]);
    }

    public function deleteThatDeletedNothingIsNotFound(): void
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 0]))->event('e1');

        try {
            $event->delete();
            Assert::fail('No exception.');
        } catch (NotFound $notFound) {
            Assert::same(
                [$notFound->method, $notFound->path, $notFound->parameters, $notFound->kind, $notFound->status],
                ['DELETE', '/api/event/e1', [], NotFound::NOT_FOUND, 200],
            );
            Assert::same($notFound->getMessage(), '`DELETE /api/event/e1` found no event of the UUID.');
        }
    }

    public function deleteOfEventGoneIsNotFound(): never
    {
        $event = $this->client(
            FakeTransport::json(self::PAYLOAD),
            FakeTransport::error(404, 'No event e1.', 'not_found'),
        )->event('e1');

        Expect::exception(NotFound::class);

        $event->delete();
    }

    public function deleteAnswerWithoutCountIsAProtocolError(): never
    {
        $event = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json([]))->event('e1');

        Expect::exception(ProtocolError::class)->withMessageContaining('`deleted` of the answer of `DELETE /api/event/e1`');

        $event->delete();
    }

    public function pathEncodesTheUuid(): void
    {
        Assert::same(Event::path('a/b c'), '/api/event/a%2Fb%20c');
        Assert::same(Event::path('e1', '/pin'), '/api/event/e1/pin');
    }

    public function modelsCallWithTheTimeoutOfTheirClient(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD), FakeTransport::json(['deleted' => 1]));

        $api->withTimeout(30.0)->event('e1')->delete();

        Assert::same($this->transport->requests[2]->timeout, 30.0);
    }

    public function dumpShowsTheDataOnly(): void
    {
        $api = $this->client(FakeTransport::json(self::PAYLOAD));

        $dump = $api->event('e1')->__debugInfo();

        Assert::same($dump, [
            'uuid' => 'e1',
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
