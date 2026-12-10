<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\Mcp\Tool\GetEvent;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\ScriptedView;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(GetEvent::class)]
final class GetEventTest
{
    public function testHeaderThenText(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::dump(['order' => 'get-event'], ['project' => 'shop']));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)
            ->startsWith("var-dump event {$record->event->uuid} at 2023-11-14T22:13:20.500+00:00, project shop\n"
                . "array:1 [ \"order\" => \"get-event\" ]\n\nDUMP\n")
            ->contains("  \"order\" => \"get-event\"\n")
            ->notContains("\e[");
    }

    public function testHeaderTellsTheReplaceKeyAndPin(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('health', context: ['replace_key' => 'health']));
        $trap->store->pin($record->event->uuid);

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains(', updated in place by replace key `health`, pinned' . "\n");
    }

    public function testKeyWithLineBreaksKeepsTheHeaderOneLine(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('health', context: ['replace_key' => "a\nb`c"]));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains(', updated in place by replace key `a b c`' . "\n");
    }

    public function testLongTextIsTruncated(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::dump(\str_repeat('long ', 100)));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid, 'max_length' => 120]);

        [$kept, $notice] = \explode("\n\n[Truncated: ", $text);
        Assert::same(\mb_strlen($kept), 120);
        Assert::string($notice)->matchesRegex('/^120 of \d+ characters shown\. Call again with a larger `max_length` for more\.]$/');
    }

    public function testTextIsCutFromTheCache(): void
    {
        $trap = Trap::scripted();
        $record = $trap->store->add(ScriptedView::event('long', \str_repeat('x', 200_000)));
        $tool = $trap->get(GetEvent::class);
        $header = "scripted event long at 1970-01-01T00:00:01.000+00:00, project default\nscripted\n\n";
        $length = \strlen($header) + 200_000;

        $first = $tool->call(['uuid' => 'long', 'max_length' => 1_000]);
        $second = $tool->call(['uuid' => 'long']);

        Assert::same(
            $first,
            $header . \str_repeat('x', 1_000 - \strlen($header))
                . "\n\n[Truncated: 1000 of $length characters shown. Call again with a larger `max_length` for more.]",
        );
        Assert::string($second)->startsWith($header . 'xxx')->contains("[Truncated: 50000 of $length characters");
        Assert::same($trap->view()->renders, 1);
    }

    public function testWholeTextIsRendered(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('long', \str_repeat('x', 200_000)));
        $tool = $trap->get(GetEvent::class);
        $tool->call(['uuid' => 'long']);

        $text = $tool->call(['uuid' => 'long', 'max_length' => 1_000_000]);

        Assert::string($text)->endsWith(\str_repeat('x', 200_000))->notContains('[Truncated');
        Assert::same($trap->view()->renders, 2);
    }

    public function testShortTextIsKept(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('short'));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid, 'max_length' => 100_000]);

        Assert::string($text)->contains('MONOLOG')->notContains('[Truncated');
    }

    public function testLogContextKeepsItsKeys(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('m', context: ['n' => 1, 'addr' => '127.0.0.1:19999']));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains("context:\n            n: 1\n            addr: 127.0.0.1:19999\n");
    }

    public function testUnknownEventFails(): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('No event with UUID `missing`: it may have been deleted. Call `events_list` for the current UUIDs.');

        (new Trap())->get(GetEvent::class)->call(['uuid' => 'missing']);
    }

    public function testDeletedEventFails(): never
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('deleted'));
        $trap->store->delete($record->event->uuid);

        Expect::exception(\InvalidArgumentException::class)->withMessageContaining('No event with UUID');

        $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);
    }

    #[DataSet([[], '`uuid` must be a non-empty string.'], 'no UUID')]
    #[DataSet([['uuid' => ''], '`uuid` must be a non-empty string.'], 'empty UUID')]
    #[DataSet([['uuid' => 1], '`uuid` must be a non-empty string.'], 'UUID number')]
    #[DataSet([['id' => 'x'], '`uuid` must be a non-empty string.'], 'old name')]
    #[DataSet([['uuid' => 'x', 'max_length' => 99], '`max_length` must be an integer from 100 to'], 'small limit')]
    public function testInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        (new Trap())->get(GetEvent::class)->call($arguments);
    }

    public function testDescription(): void
    {
        $tool = (new Trap())->get(GetEvent::class);

        Assert::same($tool->name(), 'event_get');
        Assert::same($tool->oldRoute()->name, 'get_event');
        Assert::same($tool->oldRoute()->arguments, ['id' => 'uuid']);
        Assert::same($tool->title(), 'Get event');
        Assert::string($tool->description())->contains('in full as plain text')->contains('`events_list`');
        Assert::same($tool->inputSchema()['required'], ['uuid']);
        Assert::null($tool->outputSchema(), 'The result is plain text, with no structured content.');
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
    }
}
