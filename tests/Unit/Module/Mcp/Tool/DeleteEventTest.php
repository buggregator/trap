<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Tool\DeleteEvent;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\Record;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\JsonSchema;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Buggregator\Trap\Tests\Unit\Server\Event\Stub\RecordingListener;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(DeleteEvent::class)]
final class DeleteEventTest
{
    public function testDeletesOneEvent(): void
    {
        [$trap, $records] = self::trap();
        $listener = new RecordingListener();
        $trap->store->listen($listener);
        $id = $records[1]->event->uuid;

        $result = $trap->get(DeleteEvent::class)->call(['uuid' => $id]);

        Assert::same($result, ['deleted' => 1]);
        Assert::null($trap->store->record($id));
        Assert::count($trap->store, 2);
        Assert::same($listener->calls, ["deleted:$id"]);
    }

    public function testDeletesManyEventsAndListsTheMissingOnes(): void
    {
        [$trap, $records] = self::trap();
        $first = $records[0]->event->uuid;
        $last = $records[2]->event->uuid;

        $result = $trap->get(DeleteEvent::class)->call(['uuids' => [$first, 'nope', $last, $first]]);

        Assert::same($result, ['deleted' => 2, 'not_found' => ['nope']]);
        Assert::same(\array_keys(\iterator_to_array($trap->store)), [$records[1]->event->uuid]);
    }

    public function testTwoIdsOfAnEventUpdatedInPlaceDeleteItOnce(): void
    {
        $trap = new Trap();
        $trap->store->add(new Event('a', 'monolog', [], 1.0, replaceKey: 'k'));
        $trap->store->add(new Event('b', 'monolog', [], 2.0, replaceKey: 'k'));

        $result = $trap->get(DeleteEvent::class)->call(['uuids' => ['a', 'b']]);

        Assert::same($result, ['deleted' => 1]);
        Assert::count($trap->store, 0);
    }

    public function testUnknownIdFails(): never
    {
        [$trap] = self::trap();

        Expect::exception(ToolError::class)
            ->withMessage('No event with UUID `nope`: it may have been deleted before or pushed out by newer events. Call `events_list` for the current UUIDs.');

        $trap->get(DeleteEvent::class)->call(['uuid' => 'nope']);
    }

    public function testDeletedIdFailsAndDeletesNothingMore(): void
    {
        [$trap, $records] = self::trap();
        $tool = $trap->get(DeleteEvent::class);
        $id = $records[0]->event->uuid;
        $tool->call(['uuid' => $id]);

        try {
            $tool->call(['uuids' => [$id, 'nope']]);
            Assert::fail('The call must fail.');
        } catch (ToolError $e) {
            Assert::same($e->kind, ErrorKind::NotFound);
            Assert::string($e->getMessage())->startsWith('None of the UUIDs is of a stored event: they may have been deleted');
        }

        Assert::count($trap->store, 2);
    }

    #[DataSet([[], 'Pass either `uuid`'], 'nothing')]
    #[DataSet([['uuid' => 'a', 'uuids' => ['b']], 'Pass either `uuid`'], 'both')]
    #[DataSet([['id' => 'a'], 'Pass either `uuid`'], 'old name')]
    #[DataSet([['uuid' => ''], '`uuid` must be a non-empty string.'], 'empty uuid')]
    #[DataSet([['uuid' => 42], '`uuid` must be a non-empty string.'], 'number uuid')]
    #[DataSet([['uuids' => []], '`uuids` must be a list of 1 to 200 non-empty strings.'], 'no uuids')]
    #[DataSet([['uuids' => ['a', '']], '`uuids` must be a list of 1 to 200 non-empty strings.'], 'empty item')]
    #[DataSet([['uuids' => 'a'], '`uuids` must be a list of 1 to 200 non-empty strings.'], 'string uuids')]
    #[DataSet([['uuids' => ['x' => 'a']], '`uuids` must be a list of 1 to 200 non-empty strings.'], 'object uuids')]
    public function testMalformedArgumentsDeleteNothing(array $arguments, string $message): void
    {
        [$trap] = self::trap();

        try {
            $trap->get(DeleteEvent::class)->call($arguments);
            Assert::fail('The call must fail.');
        } catch (\InvalidArgumentException $e) {
            Assert::string($e->getMessage())->startsWith($message);
        }

        Assert::count($trap->store, 3);
    }

    public function testTooManyIdsFail(): never
    {
        [$trap] = self::trap();

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('1 to 200');

        $trap->get(DeleteEvent::class)->call(['uuids' => \array_map(\strval(...), \range(1, DeleteEvent::MAX_IDS + 1))]);
    }

    #[DataSet([false], 'all found')]
    #[DataSet([true], 'some missing')]
    public function testResultConformsToOutputSchema(bool $missing): void
    {
        [$trap, $records] = self::trap();
        $tool = $trap->get(DeleteEvent::class);

        $result = $tool->call(['uuids' => [$records[0]->event->uuid, ...($missing ? ['nope'] : [])]]);

        Assert::same(JsonSchema::errors($result, (array) $tool->outputSchema()), []);
    }

    public function testIsListedAsDestructiveAndIdempotent(): void
    {
        $tool = (new Trap())->get(Tools::class)->get('event_delete');

        Assert::instanceOf($tool, DeleteEvent::class);
        Assert::same($tool->title(), 'Delete event');
        Assert::same($tool->oldRoute()->name, 'delete_event');
        Assert::same($tool->oldRoute()->arguments, ['id' => 'uuid', 'ids' => 'uuids']);
        Assert::string($tool->description())
            ->contains('up to ' . DeleteEvent::MAX_IDS . ' with `uuids`')
            ->contains('use `events_clear`');
        Assert::same($tool->annotations(), [
            'readOnlyHint' => false,
            'destructiveHint' => true,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ]);
        Assert::same(\array_keys($tool->inputSchema()['properties']), ['uuid', 'uuids']);
    }

    /**
     * @return array{Trap, list<Record>}
     */
    private static function trap(): array
    {
        $trap = new Trap();

        return [$trap, [$trap->add(Trap::dump('one')), $trap->add(Trap::log('two')), $trap->add(Trap::dump('three'))]];
    }
}
