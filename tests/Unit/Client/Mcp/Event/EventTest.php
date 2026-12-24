<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Mcp\Event;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event\Event;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Request;
use Buggregator\Trap\Client\Mcp\Internal\Transport\Response;
use Buggregator\Trap\Tests\Unit\Client\Mcp\Stub\FakeTransport;
use Testo\Assert;
use Testo\Codecov\Covers;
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

    public function eventReadsThePayloadFormatByUuid(): void
    {
        $mcp = $this->client(FakeTransport::tool(self::PAYLOAD));

        $event = $mcp->event('u1');

        Assert::same($this->transport->toolCalls(), [['tool' => 'event_get', 'uuid' => 'u1', 'format' => 'payload']]);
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
        $mcp = $this->client(FakeTransport::tool(
            ['uuid' => 'u2', 'type' => 'var-dump', 'project' => 'default', 'timestamp' => 1.5, 'is_pinned' => false, 'summary' => 'x', 'payload' => []],
        ));

        $event = $mcp->event('u2');

        Assert::same([$event->isSticky, $event->replaceKey, $event->fields], [false, null, []]);
    }

    public function eventOfNoStoredUuidIsNotFound(): never
    {
        $mcp = $this->client(FakeTransport::toolError('No event u9.', 'not_found'));

        Expect::exception(NotFound::class);

        $mcp->event('u9');
    }

    public function findEventIsNullForNoStoredUuid(): void
    {
        $mcp = $this->client(FakeTransport::toolError('No event u9.', 'not_found'));

        Assert::null($mcp->findEvent('u9'));
    }

    public function readGetsTheTextOncePerLength(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(self::PAYLOAD),
            FakeTransport::text("smtp event u1 at ...\nOrder confirmed\n\nbody"),
            FakeTransport::text('short'),
        );
        $event = $mcp->event('u1');

        $text = $event->read();
        $again = $event->read();
        $short = $event->read(100);

        Assert::same($text, "smtp event u1 at ...\nOrder confirmed\n\nbody");
        Assert::same($again, $text);
        Assert::same($short, 'short');
        Assert::same(\array_slice($this->transport->toolCalls(), 1), [
            ['tool' => 'event_get', 'uuid' => 'u1', 'max_length' => 50000],
            ['tool' => 'event_get', 'uuid' => 'u1', 'max_length' => 100],
        ]);
    }

    public function pinReturnsTheEventAsTheServerKeepsIt(): void
    {
        $mcp = $this->client(
            FakeTransport::tool(['is_pinned' => false] + self::PAYLOAD),
            FakeTransport::tool(['uuid' => 'u1-new', 'is_pinned' => true]),
            FakeTransport::tool(['uuid' => 'u1-new', 'is_pinned' => false]),
        );
        $event = $mcp->event('u1');

        $pinned = $event->pin();
        $unpinned = $pinned->unpin();

        Assert::false($event->isPinned);
        Assert::same([$pinned->uuid, $pinned->isPinned, $pinned->summary], ['u1-new', true, 'Order confirmed']);
        Assert::false($unpinned->isPinned);
        Assert::same(\array_slice($this->transport->toolCalls(), 1), [
            ['tool' => 'event_pin', 'uuid' => 'u1', 'pinned' => true],
            ['tool' => 'event_pin', 'uuid' => 'u1-new', 'pinned' => false],
        ]);
    }

    public function deleteOfEventGoneIsNotFound(): never
    {
        $mcp = $this->client(
            FakeTransport::tool(self::PAYLOAD),
            FakeTransport::tool(['deleted' => 1]),
            FakeTransport::toolError('No event u1.', 'not_found'),
        );
        $event = $mcp->event('u1');
        $event->delete();

        Expect::exception(NotFound::class);

        $event->delete();
    }

    public function modelsCallWithTheTimeoutOfTheirClient(): void
    {
        $mcp = $this->client(FakeTransport::tool(self::PAYLOAD), FakeTransport::tool(['deleted' => 1]));

        $mcp->withTimeout(30.0)->event('u1')->delete();

        Assert::same($this->transport->requests[3]->timeout, 30.0);
    }

    public function dumpShowsTheDataOnly(): void
    {
        $mcp = $this->client(FakeTransport::tool(self::PAYLOAD));

        $dump = $mcp->event('u1')->__debugInfo();

        Assert::same(\array_keys($dump), [
            'uuid', 'type', 'project', 'timestamp', 'isPinned', 'isSticky', 'replaceKey', 'summary', 'fields', 'text',
        ]);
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
