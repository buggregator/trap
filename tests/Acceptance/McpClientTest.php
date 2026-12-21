<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Acceptance;

use Buggregator\Trap\Client\Mcp;
use Buggregator\Trap\Client\Mcp\Event;
use Buggregator\Trap\Client\Mcp\Exception\NotFound;
use Buggregator\Trap\Client\Mcp\Exception\WaitTimeout;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Tests\Acceptance\Support\TrapProcess;
use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * The MCP client against a real `bin/trap --mcp`, with dumps sent by `trap()` from another PHP process.
 */
#[Test]
final class McpClientTest
{
    private ?TrapProcess $trap = null;
    private int $port = 0;
    private int $mcpPort = 0;

    #[BeforeTest]
    public function startTrap(): void
    {
        $this->port = TrapProcess::freePort();
        $this->mcpPort = TrapProcess::freePort();
        $this->trap = TrapProcess::start(
            'mcp-client',
            ["--port={$this->port}", '--sender=file', "--mcp={$this->mcpPort}"],
            ['TRAP_TCP_PORTS' => (string) $this->port, 'TRAP_MCP_PORT' => (string) $this->mcpPort],
            [$this->port, $this->mcpPort],
        );
    }

    #[AfterTest]
    public function stopTrap(): void
    {
        $this->trap?->stop();
        $this->trap?->removeWorkDir();
        $this->trap = null;
    }

    public function readiness(): void
    {
        $mcp = $this->client();
        $nobody = Mcp::create('http://127.0.0.1:' . TrapProcess::freePort() . '/mcp', timeout: 1.0);

        $ready = $mcp->isReady();
        $server = $mcp->server();

        Assert::true($ready);
        Assert::false($nobody->isReady());
        Assert::same([$server->name, $server->contract, $server->protocolVersion], ['Buggregator Trap', '1', '2025-11-25']);
        Assert::same($server->version, Info::version());
        Assert::true($server->hasTool('events_wait'));
        Assert::false($server->hasTool('wait_for_events'));
    }

    public function waitForGetsTheDumpSentAfterTheMark(): void
    {
        $mcp = $this->client();
        $start = $mcp->mark();
        $this->dump('before-the-mark');
        // Trap stores a dump on its own loop, after the sender exits: the mark goes after it is stored
        $mcp->events()->since($start)->waitFor(timeout: 10);
        $mark = $mcp->mark();

        $process = $this->startDump('after-the-mark');
        $events = $mcp->events()->since($mark)->type('var-dump')->waitFor(timeout: 10);
        $this->finish($process);

        Assert::count($events, 1);
        Assert::same($events[0]->type, 'var-dump');
        Assert::string($events[0]->summary)->contains('after-the-mark');
        Assert::string($events[0]->read())->startsWith("var-dump event {$events[0]->uuid} ")->contains('after-the-mark');
        Assert::same($mcp->event($events[0]->uuid)->summary, $events[0]->summary);
    }

    public function waitForTimesOutWithAMessage(): void
    {
        $mcp = $this->client();
        $mark = $mcp->mark();
        $this->dump('no-mail-here');
        // Stored before the wait, so the description since the mark lists it
        $mcp->events()->since($mark)->waitFor(timeout: 10);
        $query = $mcp->events()->since($mark)->type('smtp');

        try {
            $query->waitFor(timeout: 0.5);
            Assert::fail('No timeout.');
        } catch (WaitTimeout $waitTimeout) {
            Assert::same($waitTimeout->matched, []);
            Assert::string($waitTimeout->getMessage())
                ->startsWith('Waited 0.5 s for 1 events matching {"type":"smtp"} since the cursor e.')
                ->endsWith(': 0 matched.');
            Assert::string($waitTimeout->describe())->contains("came 1 events, matching or not:\n  - var-dump ")->contains('no-mail-here');
        }
    }

    public function clearDeletesWhatMatches(): void
    {
        $mcp = $this->client();
        $mark = $mcp->mark();
        $this->dump('clear-me');
        $this->dump('keep-me');
        $mcp->events()->since($mark)->waitFor(count: 2, timeout: 10);

        $cleared = $mcp->events()->since($mark)->search('clear-me')->clear();
        $left = $mcp->events()->since($mark)->all();
        $all = $mcp->events()->clear(all: true);

        Assert::same([$cleared->removed, $cleared->keptPinned], [1, 0]);
        Assert::count($left, 1);
        Assert::string($left[0]->summary)->contains('keep-me');
        Assert::same($all->removed, 1);
        Assert::same($mcp->events()->all(), []);
    }

    public function pinnedEventStaysAndDeletedEventIsGone(): void
    {
        $mcp = $this->client();
        $mark = $mcp->mark();
        $this->dump('pin-me');
        [$event] = $mcp->events()->since($mark)->waitFor(timeout: 10);

        $pinned = $event->pin();
        $cleared = $mcp->events()->clear(all: true);
        $found = $mcp->findEvent($event->uuid);
        $pinned->delete();

        Assert::true($pinned->isPinned);
        Assert::same([$cleared->removed, $cleared->keptPinned], [0, 1]);
        Assert::instanceOf($found, Event::class);
        Assert::null($mcp->findEvent($event->uuid));
    }

    public function eventOfUnknownUuidIsNotFound(): never
    {
        $mcp = $this->client();

        Expect::exception(NotFound::class)->withMessageContaining('events_list');

        $mcp->event('00000000-0000-0000-0000-000000000000');
    }

    private function client(): Mcp
    {
        return Mcp::create("http://127.0.0.1:{$this->mcpPort}/mcp", timeout: 5.0);
    }

    /**
     * Sends a dump with `trap()` from another PHP process and waits until it exits.
     */
    private function dump(string $marker): void
    {
        $this->finish($this->startDump($marker));
    }

    /**
     * Starts a PHP process that sends a dump with `trap()`.
     *
     * @return array{resource, string, resource}
     */
    private function startDump(string $marker): array
    {
        \assert($this->trap instanceof TrapProcess);
        $script = $this->trap->workDir . "/{$marker}.php";
        \file_put_contents($script, \sprintf(
            "<?php\nrequire %s;\nusleep(200000);\ntrap(['marker' => %s]);\n",
            \var_export(\realpath(Info::TRAP_ROOT . '/vendor/autoload.php'), true),
            \var_export($marker, true),
        ));
        $env = [
            'VAR_DUMPER_FORMAT' => 'server',
            'VAR_DUMPER_SERVER' => "127.0.0.1:{$this->port}",
            'XDEBUG_MODE' => 'off',
        ];
        $keep = \PHP_OS_FAMILY === 'Windows' ? ['PATH', 'SystemRoot', 'SystemDrive', 'windir', 'TEMP', 'TMP'] : ['PATH'];
        foreach ($keep as $name) {
            \getenv($name) === false or $env[$name] = (string) \getenv($name);
        }

        $process = \proc_open(
            [\PHP_BINARY, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->trap->workDir,
            $env,
        ) ?: throw new \RuntimeException('Unable to start PHP.');
        \fclose($pipes[0]);

        return [$process, $marker, $pipes[1]];
    }

    /**
     * @param array{resource, string, resource} $process
     */
    private function finish(array $process): void
    {
        [$handle, $marker, $output] = $process;
        $text = (string) \stream_get_contents($output);
        \fclose($output);
        $code = \proc_close($handle);
        $code === 0 or throw new \RuntimeException("The PHP process of `{$marker}` failed with {$code}: {$text}");
    }
}
