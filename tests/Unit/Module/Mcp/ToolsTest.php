<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\DuplicateToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\EchoTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\NamedAsOldModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\NamedAsOldTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\OldNameClashModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\OldNameClashTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\PlainTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\RenamedEchoTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\RenamedToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\SameOldNameModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\SameOldNameTool;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\ToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Internal\Container\ObjectContainer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Tools::class)]
final class ToolsTest
{
    /**
     * @param list<class-string> $modules
     */
    public static function create(array $modules = [ToolsModule::class]): Tools
    {
        $container = new ObjectContainer();

        return new Tools(new Modules($container, $modules), $container);
    }

    public function testToolsOfModulesInListOrder(): void
    {
        $tools = self::create();

        Assert::same(\array_map(static fn(object $tool): string => $tool::class, $tools->all()), [
            EchoTool::class,
            PlainTool::class,
        ]);
        Assert::instanceOf($tools->get('plain'), PlainTool::class);
        Assert::null($tools->get('missing'));
    }

    public function testNoTools(): void
    {
        Assert::same(self::create([])->all(), []);
    }

    public function testDuplicateNameFails(): never
    {
        Expect::exception(\LogicException::class)->withMessageContaining('MCP tool `echo`');

        self::create([ToolsModule::class, DuplicateToolsModule::class]);
    }

    public function testRenamedToolIsFoundByItsOldNameOnly(): void
    {
        $tools = self::create([ToolsModule::class, RenamedToolsModule::class]);

        Assert::instanceOf($tools->renamed('old_renamed'), RenamedEchoTool::class);
        Assert::null($tools->get('old_renamed'));
        Assert::instanceOf($tools->get('renamed'), RenamedEchoTool::class);
        Assert::null($tools->renamed('renamed'));
        Assert::null($tools->renamed('echo'));
        Assert::same(\array_map(static fn(Tool $tool): string => $tool->name(), $tools->all()), ['echo', 'plain', 'renamed']);
    }

    #[DataSet([[ToolsModule::class, OldNameClashModule::class], 'MCP tool `echo` of ' . OldNameClashTool::class . ' is already given by ' . EchoTool::class . '.'], 'old name of a current one')]
    #[DataSet([[OldNameClashModule::class, ToolsModule::class], 'MCP tool `echo` of ' . EchoTool::class . ' is already given by ' . OldNameClashTool::class . '.'], 'current name of an old one')]
    #[DataSet([[RenamedToolsModule::class, SameOldNameModule::class], 'MCP tool `old_renamed` of ' . SameOldNameTool::class . ' is already given by ' . RenamedEchoTool::class . '.'], 'old name twice')]
    #[DataSet([[RenamedToolsModule::class, NamedAsOldModule::class], 'MCP tool `old_renamed` of ' . NamedAsOldTool::class . ' is already given by ' . RenamedEchoTool::class . '.'], 'current name of an old one after it')]
    #[DataSet([[NamedAsOldModule::class, RenamedToolsModule::class], 'MCP tool `old_renamed` of ' . RenamedEchoTool::class . ' is already given by ' . NamedAsOldTool::class . '.'], 'old name of a current one before it')]
    public function testOldNameClashFails(array $modules, string $message): never
    {
        Expect::exception(\LogicException::class)->withMessage($message);

        self::create($modules);
    }

    public function testEveryEventToolKeepsItsOldName(): void
    {
        $tools = (new Trap())->get(Tools::class);
        $renamed = [
            'list_events' => 'events_list',
            'wait_for_events' => 'events_wait',
            'get_event' => 'event_get',
            'delete_event' => 'event_delete',
            'clear_events' => 'events_clear',
            'pin_event' => 'event_pin',
        ];

        foreach ($renamed as $old => $new) {
            Assert::same($tools->renamed($old)?->name(), $new);
            Assert::null($tools->get($old));
        }
    }
}
