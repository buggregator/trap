<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Protocol;

use Buggregator\Trap\Module\Mcp\Config\Mcp;
use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\McpStatus;
use Buggregator\Trap\Module\Mcp\Protocol\JsonRpc;
use Buggregator\Trap\Module\Mcp\Protocol\McpServer;
use Buggregator\Trap\Module\Mcp\Protocol\RpcError;
use Buggregator\Trap\Module\Mcp\Resource\EventAssets;
use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Server\Event\AssetFiles;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Proto\Frame\Binary;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\OnceStream;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\RenamedToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\ToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\WaitingToolsModule;
use Buggregator\Trap\Tests\Unit\Module\Mcp\ToolsTest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(AssetFiles::class)]
#[Test]
#[Covers(McpServer::class)]
#[Covers(Arguments::class)]
#[Covers(EventAssets::class)]
#[Covers(ErrorKind::class)]
#[Covers(ToolError::class)]
final class McpServerTest
{
    /**
     * @param list<class-string> $modules
     */
    public static function server(?array $modules = null): McpServer
    {
        return new McpServer($modules === null ? ToolsTest::create() : ToolsTest::create($modules));
    }

    #[DataSet(['2025-11-25', '2025-11-25'], 'latest')]
    #[DataSet(['2025-06-18', '2025-06-18'], 'older supported')]
    #[DataSet(['2025-03-26', '2025-03-26'], 'oldest supported')]
    #[DataSet(['2024-11-05', '2025-11-25'], 'unsupported')]
    #[DataSet([null, '2025-11-25'], 'missing')]
    public function testInitializeNegotiatesVersion(?string $requested, string $expected): void
    {
        $result = self::server()->request('initialize', ['protocolVersion' => $requested]);

        Assert::same($result['protocolVersion'], $expected);
    }

    public function testInitializeDescribesServer(): void
    {
        $result = self::server()->request('initialize', ['protocolVersion' => '2025-06-18']);

        Assert::same($result['capabilities'], ['tools' => ['listChanged' => false]]);
        Assert::same($result['serverInfo'], ['name' => 'Buggregator Trap', 'version' => Info::version()]);
        Assert::string($result['instructions'])->contains('Trap')->contains('`list_feedback`')->contains('`smtp_extract`')->contains('`list_crons`')->contains('`logs_list`')->contains('`service_map_get`');
    }

    public function testPingIsEmptyObject(): void
    {
        Assert::equals(self::server()->request('ping', []), new \stdClass());
    }

    public function testToolsList(): void
    {
        $result = self::server()->request('tools/list', []);

        Assert::equals($result, ['tools' => [
            [
                'name' => 'echo',
                'title' => 'Echo',
                'description' => 'Returns the arguments.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
                'outputSchema' => ['type' => 'object'],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'plain',
                'title' => 'Plain',
                'description' => 'Does nothing.',
                'inputSchema' => ['type' => 'object'],
            ],
        ]]);
    }

    public function testToolsListWithoutTools(): void
    {
        Assert::same(self::server([])->request('tools/list', []), ['tools' => []]);
    }

    public function testToolCallReturnsText(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']]);

        Assert::same($result, ['content' => [['type' => 'text', 'text' => 'hi']], 'isError' => false]);
    }

    public function testToolCallIsNoted(): void
    {
        $status = new McpStatus();
        $server = new McpServer(ToolsTest::create(), $status);
        $server->request('tools/list', []);
        $listed = $status->toolCalledWithin(60.0);

        $server->request('tools/call', ['name' => 'echo', 'arguments' => []]);

        Assert::false($listed);
        Assert::true($status->toolCalledWithin(60.0));
    }

    public function testToolCallReturnsArrayAsStructuredContentAndJsonText(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['id' => 1]]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => '{"id":1}']],
            'isError' => false,
            'structuredContent' => ['id' => 1],
        ]);
    }

    #[DataSet(['2025-11-25'], 'latest')]
    #[DataSet(['2025-06-18'], 'older')]
    public function testToolCallOfNewerProtocolSendsNoJsonCopy(string $protocol): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['id' => 1]], protocol: $protocol);

        Assert::same($result, ['content' => [], 'isError' => false, 'structuredContent' => ['id' => 1]]);
    }

    public function testToolCallSendsJsonCopyWhenConfigured(): void
    {
        $config = new Mcp();
        $config->contentJson = true;
        $server = new McpServer(ToolsTest::create(), config: $config);

        $result = $server->request('tools/call', ['name' => 'echo', 'arguments' => ['id' => 1]], protocol: '2025-11-25');

        Assert::same($result['content'], [['type' => 'text', 'text' => '{"id":1}']]);
        Assert::same($result['structuredContent'], ['id' => 1]);
    }

    public function testToolCallOfNewerProtocolKeepsText(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']], protocol: '2025-11-25');

        Assert::same($result, ['content' => [['type' => 'text', 'text' => 'hi']], 'isError' => false]);
    }

    public function testInitializeTellsContractVersion(): void
    {
        $result = self::server()->request('initialize', ['protocolVersion' => '2025-11-25']);

        Assert::same($result['_meta'], ['buggregator.dev/contract' => '1']);
    }

    public function testEventGetDeclaresNoOutputSchema(): void
    {
        $tools = (new McpServer((new Trap())->get(Tools::class)))->request('tools/list', [])['tools'];

        $eventGet = \array_values(\array_filter($tools, static fn(array $tool): bool => $tool['name'] === 'event_get'))[0];

        Assert::false(\array_key_exists('outputSchema', $eventGet));
    }

    public function testEmptyArrayIsEmptyObject(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo']);

        Assert::same($result['content'], [['type' => 'text', 'text' => '{}']]);
        Assert::equals($result['structuredContent'], new \stdClass());
    }

    public function testListResultIsToolError(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['list' => [1, 2]]]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => 'Tool echo returned a list instead of an object.']],
            'isError' => true,
            '_meta' => [ErrorKind::META => 'internal'],
        ]);
    }

    public function testFailedToolIsErrorResult(): void
    {
        $result = self::server()->request('tools/call', ['name' => 'echo', 'arguments' => ['fail' => 'Broken']]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => 'Broken']],
            'isError' => true,
            '_meta' => [ErrorKind::META => 'internal'],
        ]);
    }

    #[DataSet(['event_get', ['uuid' => ''], 'invalid_argument'], 'malformed argument')]
    #[DataSet(['events_list', ['type' => []], 'invalid_argument'], 'condition that takes nothing')]
    #[DataSet(['event_get', ['uuid' => 'missing'], 'not_found'], 'no event')]
    #[DataSet(['event_pin', ['uuid' => 'missing'], 'not_found'], 'no event to pin')]
    #[DataSet(['event_delete', ['uuids' => ['missing']], 'not_found'], 'none of the events to delete')]
    #[DataSet(['profile_summary', ['id' => 'missing'], 'not_found'], 'no profile')]
    #[DataSet(['xdebug_trace_summary', ['uuid' => 'missing'], 'not_found'], 'no Xdebug trace')]
    #[DataSet(['xdebug_sessions', [], 'unavailable'], 'Xdebug off')]
    #[DataSet(['xdebug_eval', ['expression' => '1'], 'unavailable'], 'eval off')]
    public function testFailedCallTellsItsKind(string $tool, array $arguments, string $kind): void
    {
        $server = new McpServer(self::filledTrap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);

        Assert::true($result['isError']);
        Assert::same($result['_meta'], [ErrorKind::META => $kind]);
    }

    public function testFilterThatHitsAPcreLimitIsLimitExceeded(): void
    {
        $trap = new Trap();
        $trap->add(Trap::dump(\str_repeat('a', 40) . 'b'));
        $server = new McpServer($trap->get(Tools::class));
        $limit = \ini_get('pcre.backtrack_limit');
        $jit = \ini_get('pcre.jit');
        // Without JIT the limit is of backtracking: the error is the same on every platform
        \ini_set('pcre.backtrack_limit', '1000');
        \ini_set('pcre.jit', '0');

        try {
            $result = $server->request('tools/call', [
                'name' => 'events_list',
                'arguments' => ['search' => '(a+)+$', 'regex' => true],
            ]);
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
            \ini_set('pcre.jit', (string) $jit);
        }

        Assert::true($result['isError']);
        Assert::string($result['content'][0]['text'])->contains('Backtrack limit exhausted');
        Assert::same($result['_meta'], [ErrorKind::META => 'limit_exceeded']);
    }

    public function testToolErrorOfAKindKeepsIt(): void
    {
        Assert::same(ErrorKind::of(ToolError::notFound('')), ErrorKind::NotFound);
        Assert::same(ErrorKind::of(ToolError::limitExceeded('')), ErrorKind::LimitExceeded);
        Assert::same(ErrorKind::of(ToolError::unavailable('')), ErrorKind::Unavailable);
        Assert::same(ErrorKind::of(new \InvalidArgumentException()), ErrorKind::InvalidArgument);
        Assert::same(ErrorKind::of(new \LogicException()), ErrorKind::Internal);
    }

    public function testWaitingToolFailsInBatch(): void
    {
        $server = self::server([WaitingToolsModule::class]);

        $waiting = $server->request('tools/call', ['name' => 'wait'], batch: true);
        $other = $server->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']], batch: true);
        $single = $server->request('tools/call', ['name' => 'wait']);

        Assert::true($waiting['isError']);
        Assert::string($waiting['content'][0]['text'])->contains("`wait` can't run in a JSON-RPC batch");
        Assert::same($waiting['_meta'], [ErrorKind::META => 'invalid_argument']);
        Assert::false($other['isError']);
        Assert::same($single['content'], [['type' => 'text', 'text' => 'done']]);
    }

    #[DataSet(['events_list', ['tpye' => 'monolog']], 'events_list')]
    #[DataSet(['events_wait', ['timeout' => 0, 'cout' => 1]], 'events_wait')]
    #[DataSet(['events_facets', ['feilds' => ['level']]], 'events_facets')]
    #[DataSet(['event_get', ['uuid' => 'abc', 'max_lenght' => 100]], 'event_get')]
    #[DataSet(['event_delete', ['uuidz' => ['abc']]], 'event_delete')]
    #[DataSet(['events_clear', ['sinse' => 'abc:1']], 'events_clear')]
    #[DataSet(['event_pin', ['uuid' => 'abc', 'pin' => true]], 'event_pin')]
    #[DataSet(['profile_summary', ['id' => 'abc', 'metric' => 'wt']], 'profile_summary')]
    #[DataSet(['profile_top', ['id' => 'abc', 'sort_by' => 'inclusive']], 'profile_top')]
    #[DataSet(['profile_calls', ['id' => 'abc', 'fn' => 'main()']], 'profile_calls')]
    #[DataSet(['profile_call_graph', ['id' => 'abc', 'functon' => 'main()']], 'profile_call_graph')]
    #[DataSet(['traces_list', ['errors_only' => true]], 'traces_list')]
    #[DataSet(['traces_wait', ['errors_only' => true]], 'traces_wait')]
    #[DataSet(['trace_get', ['trace_id' => 'abc', 'spans' => 10]], 'trace_get')]
    #[DataSet(['list_feedback', ['event' => 'abc']], 'list_feedback')]
    #[DataSet(['smtp_extract', ['uuid' => 'abc', 'pattern' => '\d+']], 'smtp_extract')]
    #[DataSet(['list_queue_jobs', ['queues' => 'emails']], 'list_queue_jobs')]
    #[DataSet(['list_crons', ['slugs' => 'abc']], 'list_crons')]
    #[DataSet(['service_map_get', ['window' => '1h']], 'service_map_get')]
    #[DataSet(['logs_list', ['window' => '1h']], 'logs_list')]
    #[DataSet(['logs_wait', ['offset' => 1]], 'logs_wait')]
    #[DataSet(['xdebug_trace_summary', ['id' => 'abc']], 'xdebug_trace_summary')]
    #[DataSet(['xdebug_trace_calls', ['uuid' => 'abc', 'q' => 'fib']], 'xdebug_trace_calls')]
    #[DataSet(['xdebug_trace_call', ['uuid' => 'abc', 'ofset' => 1]], 'xdebug_trace_call')]
    #[DataSet(['xdebug_sessions', ['all' => true]], 'xdebug_sessions')]
    #[DataSet(['xdebug_location', ['session' => '1']], 'xdebug_location')]
    #[DataSet(['xdebug_stack', ['depth' => 1]], 'xdebug_stack')]
    #[DataSet(['xdebug_variables', ['session_id' => '1', 'var' => '$a']], 'xdebug_variables')]
    #[DataSet(['xdebug_eval', ['expr' => '1']], 'xdebug_eval')]
    #[DataSet(['xdebug_continue', ['cmd' => 'run']], 'xdebug_continue')]
    #[DataSet(['xdebug_wait', ['seconds' => 1]], 'xdebug_wait')]
    #[DataSet(['xdebug_breakpoints', ['action' => 'set', 'path' => '/a.php']], 'xdebug_breakpoints')]
    public function testUndeclaredArgumentIsToolError(string $tool, array $arguments): void
    {
        $trap = self::filledTrap();
        $tools = $trap->get(Tools::class);
        $declared = \array_keys((array) $tools->get($tool)?->inputSchema()['properties']);
        $unknown = \array_values(\array_diff(\array_keys($arguments), $declared));

        $result = (new McpServer($tools))->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);

        Assert::same($result, ['content' => [['type' => 'text', 'text' => \sprintf(
            'Unknown argument `%s`; `%s` takes: `%s`.',
            $unknown[0],
            $tool,
            \implode('`, `', $declared),
        )]], 'isError' => true, '_meta' => [ErrorKind::META => 'invalid_argument']]);
        // Nothing ran: `events_clear` deleted no events
        Assert::count($trap->store, 2);
    }

    public function testEveryToolHasUndeclaredArgumentDataSet(): void
    {
        $covered = [];
        $method = new \ReflectionMethod(self::class, 'testUndeclaredArgumentIsToolError');
        foreach ($method->getAttributes(DataSet::class) as $attribute) {
            $covered[] = $attribute->getArguments()[0][0];
        }
        $names = \array_map(static fn(Tool $tool): string => $tool->name(), (new Trap())->get(Tools::class)->all());
        \sort($covered);
        \sort($names);

        Assert::same($covered, $names);
    }

    public function testUndeclaredArgumentsAreAllNamed(): void
    {
        $server = new McpServer((new Trap())->get(Tools::class));

        $result = $server->request('tools/call', [
            'name' => 'trace_get',
            'arguments' => ['trace_id' => 'abc', 'spans' => 10, '0' => 1, 'max_length' => 100],
        ]);

        Assert::same($result, ['content' => [[
            'type' => 'text',
            'text' => 'Unknown arguments `spans`, `0`; `trace_get` takes: `trace_id`, `project`, `format`, `max_length`, `max_spans`.',
        ]], 'isError' => true, '_meta' => [ErrorKind::META => 'invalid_argument']]);
    }

    public function testDeclaredArgumentsRun(): void
    {
        $trap = self::filledTrap();

        $result = (new McpServer($trap->get(Tools::class)))
            ->request('tools/call', ['name' => 'events_clear', 'arguments' => ['type' => 'monolog']]);

        Assert::false($result['isError']);
        Assert::false(isset($result['_meta']));
        Assert::count($trap->store, 1);
    }

    public function testToolsListHasNoOldNames(): void
    {
        $names = \array_column(
            (new McpServer((new Trap())->get(Tools::class)))->request('tools/list', [])['tools'],
            'name',
        );

        Assert::array($names)
            ->contains('events_list')
            ->contains('event_get')
            ->notContains('list_events')
            ->notContains('wait_for_events')
            ->notContains('get_event')
            ->notContains('delete_event')
            ->notContains('clear_events')
            ->notContains('pin_event');
    }

    public function testOldNameReturnsTheOldShapeMarkedDeprecated(): void
    {
        $trap = self::filledTrap();
        $server = new McpServer($trap->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'list_events', 'arguments' => ['type' => 'monolog']]);

        Assert::false($result['isError']);
        Assert::same($result['_meta'], [McpServer::DEPRECATED => 'renamed to events_list']);
        $event = $result['structuredContent']['events'][0];
        Assert::same(\array_keys($event), ['id', 'type', 'project', 'time', 'summary', 'fields']);
        Assert::same($event['summary'], 'ERROR app: Payment declined');
        Assert::same(\json_decode($result['content'][0]['text'], true), $result['structuredContent']);
    }

    public function testOldNamesOfTheEventTools(): void
    {
        $trap = new Trap();
        $uuid = $trap->add(Trap::dump('hi'))->event->uuid;
        $trap->add(Trap::log('Payment declined'));
        $server = new McpServer($trap->get(Tools::class));
        $call = static fn(string $name, array $arguments): array => $server->request(
            'tools/call',
            ['name' => $name, 'arguments' => $arguments],
        );

        $text = $call('get_event', ['id' => $uuid]);
        $pinned = $call('pin_event', ['id' => $uuid]);
        $waited = $call('wait_for_events', ['since' => 'e.' . $trap->store->id . ':0', 'timeout' => 0, 'count' => 1]);
        $deleted = $call('delete_event', ['ids' => [$uuid]]);
        $cleared = $call('clear_events', []);

        Assert::string($text['content'][0]['text'])->contains($uuid);
        Assert::same($text['_meta'], [McpServer::DEPRECATED => 'renamed to event_get']);
        Assert::same($pinned['structuredContent'], ['id' => $uuid, 'pinned' => true]);
        Assert::same($pinned['_meta'], [McpServer::DEPRECATED => 'renamed to event_pin']);
        Assert::same($waited['structuredContent']['events'][0]['id'], $uuid);
        Assert::same($waited['structuredContent']['events'][0]['pinned'], true);
        Assert::same($waited['_meta'], [McpServer::DEPRECATED => 'renamed to events_wait']);
        Assert::same($deleted['structuredContent'], ['deleted' => 1]);
        Assert::same($deleted['_meta'], [McpServer::DEPRECATED => 'renamed to event_delete']);
        Assert::same($cleared['_meta'], [McpServer::DEPRECATED => 'renamed to events_clear']);
        Assert::count($trap->store, 0);
    }

    #[DataSet(['get_event', ['uuid' => 'abc'], 'Unknown argument `uuid`; `get_event` takes: `id`, `max_length`.'], 'new argument')]
    #[DataSet(['get_event', ['id' => 'abc', 'format' => 'payload'], 'Unknown argument `format`; `get_event` takes: `id`, `max_length`.'], 'format')]
    #[DataSet(['delete_event', ['uuids' => ['abc']],'Unknown argument `uuids`; `delete_event` takes: `id`, `ids`.'], 'new list')]
    #[DataSet(['pin_event', ['uuid' => 'abc'], 'Unknown argument `uuid`; `pin_event` takes: `id`, `pinned`.'], 'pin')]
    public function testOldNameTakesOnlyTheOldArguments(string $tool, array $arguments, string $message): void
    {
        $trap = self::filledTrap();

        $result = (new McpServer($trap->get(Tools::class)))
            ->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
            '_meta' => [
                McpServer::DEPRECATED => 'renamed to ' . $trap->get(Tools::class)->renamed($tool)?->name(),
                ErrorKind::META => 'invalid_argument',
            ],
        ]);
    }

    public function testFailureOfAnOldNameIsMarkedDeprecated(): void
    {
        $server = new McpServer(self::filledTrap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'get_event', 'arguments' => ['id' => 'missing']]);

        Assert::same($result, [
            'content' => [[
                'type' => 'text',
                'text' => 'No event with UUID `missing`: it may have been deleted. Call `events_list` for the current UUIDs.',
            ]],
            'isError' => true,
            '_meta' => [McpServer::DEPRECATED => 'renamed to event_get', ErrorKind::META => 'not_found'],
        ]);
    }

    #[DataSet(['get_event', [], '`id` must be a non-empty string.'], 'missing')]
    #[DataSet(['pin_event', ['id' => ''], '`id` must be a non-empty string.'], 'empty')]
    #[DataSet(['delete_event', ['id' => 'a', 'ids' => ['b']], 'Pass either `id`, the UUID of one event, or `ids`, a list of them.'], 'both')]
    #[DataSet(['delete_event', ['ids' => []], '`ids` must be a list of 1 to 200 non-empty strings.'], 'empty list')]
    public function testErrorOfAnOldNameNamesTheOldArguments(string $tool, array $arguments, string $message): void
    {
        $server = new McpServer(self::filledTrap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => $tool, 'arguments' => $arguments]);

        Assert::same($result['content'][0]['text'], $message);
        Assert::true($result['isError']);
        Assert::same($result['_meta'][ErrorKind::META], 'invalid_argument');
    }

    public function testFirstCallOfEachOldNameIsLogged(): void
    {
        $output = new BufferedOutput();
        $server = new McpServer(self::filledTrap()->get(Tools::class), logger: new Logger($output));

        $server->request('tools/call', ['name' => 'list_events', 'arguments' => []]);
        $server->request('tools/call', ['name' => 'list_events', 'arguments' => ['limit' => 1]]);
        $server->request('tools/call', ['name' => 'events_list', 'arguments' => []]);
        $server->request('tools/call', ['name' => 'get_event', 'arguments' => ['id' => 'missing']]);
        $server->request('tools/call', ['name' => 'get_event', 'arguments' => ['id' => 'missing']]);

        Assert::same(\explode("\n", \trim(\preg_replace('/\e\[[\d;]*m/', '', $output->fetch()))), [
            'MCP tool `list_events` is called by its old name: it is renamed to `events_list`, and a release may remove the old name.',
            'MCP tool `get_event` is called by its old name: it is renamed to `event_get`, and a release may remove the old name.',
        ]);
    }

    public function testOldNameWithoutLoggerRuns(): void
    {
        $result = self::server([ToolsModule::class, RenamedToolsModule::class])
            ->request('tools/call', ['name' => 'old_renamed', 'arguments' => ['old' => 'hi']]);

        Assert::same($result, [
            'content' => [['type' => 'text', 'text' => '{"was":{"new":"hi"}}']],
            'isError' => false,
            'structuredContent' => ['was' => ['new' => 'hi']],
            '_meta' => [McpServer::DEPRECATED => 'renamed to renamed'],
        ]);
    }

    public function testWaitingToolByItsOldNameFailsInBatchMarkedDeprecated(): void
    {
        $server = new McpServer(self::filledTrap()->get(Tools::class));

        $result = $server->request('tools/call', ['name' => 'wait_for_events'], batch: true);

        Assert::true($result['isError']);
        Assert::string($result['content'][0]['text'])->contains("`wait_for_events` can't run in a JSON-RPC batch");
        Assert::same($result['_meta'], [
            McpServer::DEPRECATED => 'renamed to events_wait',
            ErrorKind::META => 'invalid_argument',
        ]);
    }

    #[DataSet([['name' => 'missing']], 'unknown tool')]
    #[DataSet([[]], 'no name')]
    #[DataSet([['name' => 'echo', 'arguments' => 'text']], 'arguments not an object')]
    #[DataSet([['name' => 'echo', 'arguments' => [1, 2]]], 'arguments a list')]
    public function testInvalidToolCallParams(array $params): never
    {
        Expect::exception(RpcError::class)->withCode(RpcError::INVALID_PARAMS);

        self::server()->request('tools/call', $params);
    }

    public function testUnknownMethod(): never
    {
        Expect::exception(RpcError::class)->withCode(RpcError::METHOD_NOT_FOUND)->withMessage('Method not found: nope');

        self::server()->request('nope', []);
    }

    public function testResourcesCapabilityWithAssets(): void
    {
        $result = self::assetServer(new Trap())->request('initialize', ['protocolVersion' => '2025-11-25']);

        Assert::same($result['capabilities'], [
            'tools' => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
        ]);
    }

    public function testContainerGivesTheServerItsAssets(): void
    {
        $result = (new Trap())->get(McpServer::class)->request('initialize', []);

        Assert::true(isset($result['capabilities']['resources']));
    }

    public function testResourceTemplateAndEmptyList(): void
    {
        $server = self::assetServer(new Trap());

        $templates = $server->request('resources/templates/list', []);
        $list = $server->request('resources/list', []);

        Assert::same($templates['resourceTemplates'][0]['uriTemplate'], 'buggregator://events/{uuid}/assets/{asset}');
        Assert::same($templates['resourceTemplates'][0]['name'], 'event-asset');
        Assert::same($list, ['resources' => []]);
    }

    #[DataSet(['resources/list'], 'list')]
    #[DataSet(['resources/templates/list'], 'templates')]
    #[DataSet(['resources/read'], 'read')]
    public function testNoResourcesWithoutAssets(string $method): never
    {
        Expect::exception(RpcError::class)->withCode(RpcError::METHOD_NOT_FOUND);

        self::server()->request($method, ['uri' => 'buggregator://events/a/assets/b']);
    }

    public function testEventGetLinksAssetsAfterTheJsonCopy(): void
    {
        $trap = new Trap();
        $record = $trap->add(new Binary(Stream::create("\x00\x01\x02")));
        $server = self::assetServer($trap);
        $arguments = ['uuid' => $record->event->uuid, 'format' => 'payload'];

        $config = new Mcp();
        $config->contentJson = true;
        $copying = new McpServer($trap->get(Tools::class), config: $config, assets: $trap->get(EventAssets::class));

        $new = $server->request('tools/call', ['name' => 'event_get', 'arguments' => $arguments], protocol: '2025-11-25');
        $copied = $copying->request('tools/call', ['name' => 'event_get', 'arguments' => $arguments], protocol: '2025-06-18');

        $uri = $new['structuredContent']['assets'][0]['uri'];
        $link = ['type' => 'resource_link', 'uri' => $uri, 'name' => $new['structuredContent']['assets'][0]['name'], 'mimeType' => 'application/octet-stream', 'size' => 3];
        Assert::same($new['content'], [$link]);
        Assert::count($copied['content'], 2);
        Assert::same($copied['content'][0]['type'], 'text');
        Assert::same($copied['content'][1], $link);
    }

    /**
     * MCP 2025-03-26 has no `resource_link`: the asset URIs of the JSON copy are all such a client gets.
     */
    public function testEventGetOfTheOldestProtocolSendsNoLinks(): void
    {
        $trap = new Trap();
        $record = $trap->add(new Binary(Stream::create("\x00\x01\x02")));

        $result = self::assetServer($trap)->request(
            'tools/call',
            ['name' => 'event_get', 'arguments' => ['uuid' => $record->event->uuid, 'format' => 'payload']],
            protocol: '2025-03-26',
        );

        Assert::count($result['content'], 1);
        Assert::same($result['content'][0]['type'], 'text');
        Assert::same(
            \json_decode($result['content'][0]['text'], true)['assets'][0]['uri'],
            $result['structuredContent']['assets'][0]['uri'],
        );
    }

    public function testTooLargeResourceIsAnErrorWithItsSize(): void
    {
        $trap = new Trap();
        $size = EventAssets::MAX_READ_BYTES + 1;
        // The stream tells no size; the file does, and nothing is read
        $stream = new OnceStream('abc', seekable: true);
        $file = new AttachedFile('f1', new UploadedFile($stream, $size, \UPLOAD_ERR_OK, 'big.bin'));
        $trap->store->add(new Event('e1', 'http-dump', [], 1.0, assets: new \ArrayObject(['f1' => $file])));
        $rpc = new JsonRpc(self::assetServer($trap));

        $response = $rpc->process([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'resources/read',
            'params' => ['uri' => 'buggregator://events/e1/assets/f1'],
        ]);

        Assert::same($response['error']['code'], RpcError::INTERNAL_ERROR);
        Assert::same($response['error']['data'], ['size' => $size, 'limit' => EventAssets::MAX_READ_BYTES]);
        Assert::string($response['error']['message'])->contains((string) $size)->contains('web UI');
        Assert::same($stream->bytesRead, 0);
    }

    #[DataSet([false], 'read once')]
    #[DataSet([true], 'seekable')]
    public function testResourceOfNoKnownSizeIsReadOneBytePastTheCapAtMost(bool $seekable): void
    {
        $trap = new Trap();
        $stream = new OnceStream(\str_repeat('x', EventAssets::MAX_READ_BYTES + 10), $seekable);
        $trap->store->add(new Event('e1', 'http-dump', [], 1.0, assets: new \ArrayObject(['f1' => new AttachedFile('f1', self::unsized($stream))])));
        $server = self::assetServer($trap);
        $read = static function () use ($server): RpcError {
            try {
                $server->request('resources/read', ['uri' => 'buggregator://events/e1/assets/f1']);
            } catch (RpcError $e) {
                return $e;
            }
            Assert::fail('The read must be refused.');
        };

        $first = $read();
        $readFirst = $stream->bytesRead;
        $second = $read();

        Assert::same($readFirst, EventAssets::MAX_READ_BYTES + 1);
        Assert::same($first->getCode(), RpcError::INTERNAL_ERROR);
        Assert::same($first->data, ['size' => EventAssets::MAX_READ_BYTES + 1, 'limit' => EventAssets::MAX_READ_BYTES]);
        Assert::string($first->getMessage())->contains('at least');
        Assert::same($second->data, $first->data, 'No copy of the rest is kept and given.');
    }

    public function testResourceOfAStreamThatReadsOnceIsReadAgain(): void
    {
        $trap = new Trap();
        $file = new AttachedFile('f1', new UploadedFile(new OnceStream('abc'), 3, \UPLOAD_ERR_OK, 'a.txt', 'text/plain'));
        $trap->store->add(new Event('e1', 'http-dump', [], 1.0, assets: new \ArrayObject(['f1' => $file])));
        $server = self::assetServer($trap);
        $read = static fn(): string => $server->request('resources/read', ['uri' => 'buggregator://events/e1/assets/f1'])['contents'][0]['blob'];

        Assert::same([$read(), $read()], ['YWJj', 'YWJj']);
    }

    public function testResourceReadGivesTheBytes(): void
    {
        $trap = new Trap();
        $record = $trap->add(new Binary(Stream::create("\x00\x01\x02")));
        $server = self::assetServer($trap);
        $uri = $server->request('tools/call', ['name' => 'event_get', 'arguments' => [
            'uuid' => $record->event->uuid,
            'format' => 'payload',
        ]])['structuredContent']['assets'][0]['uri'];

        $result = $server->request('resources/read', ['uri' => $uri]);

        Assert::same($result, ['contents' => [['uri' => $uri, 'mimeType' => 'application/octet-stream', 'blob' => 'AAEC']]]);
        Assert::same($server->request('resources/read', ['uri' => $uri])['contents'][0]['blob'], 'AAEC', 'Read again from the start.');
    }

    public function testResourceOfADeletedEventIsNotFound(): never
    {
        $trap = new Trap();
        $record = $trap->add(new Binary(Stream::create('abc')));
        $id = \array_key_first(\iterator_to_array($record->event->assets ?? []));
        $trap->store->delete($record->event->uuid);

        Expect::exception(RpcError::class)->withCode(RpcError::RESOURCE_NOT_FOUND)->withMessageContaining('No event with UUID');

        self::assetServer($trap)->request('resources/read', ['uri' => "buggregator://events/{$record->event->uuid}/assets/$id"]);
    }

    #[DataSet(['buggregator://events/x/files/y'], 'not an asset URI')]
    #[DataSet(['file:///etc/passwd'], 'another scheme')]
    #[DataSet(['buggregator://events/missing/assets/y'], 'no event')]
    public function testUnknownResourceIsNotFound(string $uri): never
    {
        Expect::exception(RpcError::class)->withCode(RpcError::RESOURCE_NOT_FOUND);

        self::assetServer(new Trap())->request('resources/read', ['uri' => $uri]);
    }

    public function testUnknownAssetOfAnEventIsNotFound(): never
    {
        $trap = new Trap();
        $uuid = $trap->add(Trap::dump('hi'))->event->uuid;

        Expect::exception(RpcError::class)->withCode(RpcError::RESOURCE_NOT_FOUND)->withMessageContaining('has no asset `y`');

        self::assetServer($trap)->request('resources/read', ['uri' => "buggregator://events/$uuid/assets/y"]);
    }

    public function testResourceReadWithoutUriIsInvalid(): never
    {
        Expect::exception(RpcError::class)->withCode(RpcError::INVALID_PARAMS);

        self::assetServer(new Trap())->request('resources/read', []);
    }

    /**
     * A file that tells no size, as its stream doesn't.
     */
    private static function unsized(StreamInterface $stream): UploadedFileInterface
    {
        return new class($stream) implements UploadedFileInterface {
            public function __construct(
                private readonly StreamInterface $stream,
            ) {}

            public function getStream(): StreamInterface
            {
                return $this->stream;
            }

            public function moveTo(string $targetPath): void
            {
                throw new \LogicException('Not moved in a test.');
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function getError(): int
            {
                return \UPLOAD_ERR_OK;
            }

            public function getClientFilename(): ?string
            {
                return 'stream.bin';
            }

            public function getClientMediaType(): ?string
            {
                return null;
            }
        };
    }

    private static function assetServer(Trap $trap): McpServer
    {
        return new McpServer($trap->get(Tools::class), assets: $trap->get(EventAssets::class));
    }

    private static function filledTrap(): Trap
    {
        $trap = new Trap();
        $trap->add(Trap::dump('hi'));
        $trap->add(Trap::log('Payment declined'));

        return $trap;
    }
}
