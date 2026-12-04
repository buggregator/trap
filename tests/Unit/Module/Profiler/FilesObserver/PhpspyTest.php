<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\FilesObserver;

use Buggregator\Trap\Module\Profiler\BuildLock;
use Buggregator\Trap\Module\Profiler\Config\Phpspy as Config;
use Buggregator\Trap\Module\Profiler\FilesObserver\EndedTrace;
use Buggregator\Trap\Module\Profiler\FilesObserver\Phpspy;
use Buggregator\Trap\Module\Profiler\FilesObserver\PhpspyFile;
use Buggregator\Trap\Module\Profiler\FilesObserver\TraceAnchor;
use Buggregator\Trap\Module\Profiler\Frame;
use Buggregator\Trap\Module\Profiler\InterimFrame;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder;
use Buggregator\Trap\Server\Event\EventConsumers;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Service\FilesObserver\FileInfo;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(Phpspy::class)]
#[Covers(PhpspyFile::class)]
#[Covers(TraceAnchor::class)]
#[Covers(EndedTrace::class)]
#[Covers(EventConsumers::class)]
#[Covers(Frame::class)]
#[Covers(InterimFrame::class)]
#[Test]
final class PhpspyTest
{
    private const STUB = __DIR__ . '/../../../../Stub/phpspy/default.txt';

    /** When the trace was written last, as its mtime */
    private const WRITTEN = 1_800_000_000;

    private string $dir;
    private string $path;
    private float $now;
    private BufferedOutput $output;

    public function testTraceTakesTheBuildLockInItsTurn(): void
    {
        $lock = new BuildLock(maxWaiting: 0);
        $converter = $this->converter(lock: $lock);
        $this->write("0 a /x:1\n\n");
        $info = self::info($this->path);
        // Another profile is being built
        $other = new \Fiber(static fn() => $lock->run(static fn() => \Fiber::suspend()));
        $other->start();

        $follow = new \Fiber(static fn(): array => \iterator_to_array($converter->follow($info), false));
        $follow->start();
        $convert = new \Fiber(static fn(): array => \iterator_to_array($converter->convert($info), false));
        $convert->start();
        $waits = !$convert->isTerminated();
        $other->resume();
        $convert->resume();

        Assert::same($follow->getReturn(), []);
        Assert::true($waits);
        Assert::same($convert->getReturn()[0]->payload->getProfile()->peaks->ct, 1);
    }

    public function testCompactedProfileIsToldInTheConsole(): void
    {
        $converter = $this->converter(new ProfileBuilder(maxNodes: 1));
        $this->write("0 a /x:1\n\n0 b /x:1\n\n0 c /x:1\n1 d /x:1\n\n");
        $this->follow($converter);

        $this->convert($converter);

        Assert::string($this->output->fetch())->contains('phpspy: trace.txt is compacted to 1 call tree nodes');
    }

    public function testRemovedTraceIsReadFromItsStartWhenItComesBack(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n0 a /x:1\n\n");
        $this->follow($converter);
        $this->now += 20.0;
        \iterator_to_array($converter->convert(self::info($this->path)), false);
        $path = self::info($this->path)->path;
        \unlink($this->path);
        $converter->forget($path);

        $this->write("0 a /x:1\n\n0 a /x:1\n\n0 a /x:1\n\n");
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 3);
    }

    public function testTraceIsToldOnceWhileItGrows(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n");
        $converter->validate(self::info($this->path));
        // Not a trace by its start now, but its verdict stands while it grows
        $this->write("not a trace\n" . \str_repeat('x', 100));

        Assert::true($converter->validate(self::info($this->path)));
    }

    /**
     * A frame of a growing profile is sent on as it was made, as by a remote sender: it stays an update.
     */
    public function testInterimFrameReadBackStaysInterim(): void
    {
        $profile = (new ProfileBuilder())->phpspy("0 a /x:1\n\n");
        $frame = new InterimFrame(Frame\Payload::new(Frame\Type::Phpspy, static fn() => $profile));

        $read = InterimFrame::fromString((string) $frame, new \DateTimeImmutable());

        Assert::instanceOf($read, InterimFrame::class);
        Assert::same($frame->getSize(), 0);
    }

    public function testTellsTracesByTheirFirstRecord(): void
    {
        $converter = $this->converter();
        \file_put_contents($this->dir . '/text', "hello\n");
        \file_put_contents($this->dir . '/empty', '');
        \file_put_contents($this->path, "0 a /x:1\n");

        Assert::same($converter->validate(self::info($this->path)), true);
        Assert::same($converter->validate(self::info($this->dir . '/text')), false);
        Assert::same($converter->validate(self::info($this->dir . '/empty')), false);
    }

    public function testTellsAgainAFileWrittenAnewSmaller(): void
    {
        $converter = $this->converter();
        \file_put_contents($this->path, "hello there\n");
        Assert::same($converter->validate(self::info($this->path)), false);

        \file_put_contents($this->path, "0 a /x:1\n");

        Assert::same($converter->validate(self::info($this->path)), true);
    }

    public function testTellsAgainAFileThatWasNoTraceWhenItChanges(): void
    {
        $converter = $this->converter();
        \file_put_contents($this->path, "hello\n");
        Assert::same($converter->validate(self::info($this->path)), false);

        \file_put_contents($this->path, "0 a /x:1\n\n0 a /x:1\n\n");

        Assert::same($converter->validate(self::info($this->path)), true);
    }

    /**
     * phpspy runs as root: its trace may be private to it.
     */
    public function testUnreadableFileIsWarnedOnce(): void
    {
        $this->write('anything');
        $this->lock();
        $converter = $this->converter();

        $valid = $converter->validate(self::info($this->path));
        $converter->validate(self::info($this->path));

        Assert::same($valid, false);
        Assert::same(\substr_count($this->output->fetch(), 'phpspy: trace.txt can not be read.'), 1);
    }

    public function testRemovedFileIsNotToldUnreadable(): void
    {
        $converter = $this->converter();

        $valid = $converter->validate(new FileInfo($this->dir . '/gone.txt', 10, 0, 0));

        Assert::same($valid, false);
        Assert::same($this->output->fetch(), '');
    }

    public function testFollowedTraceThatCanNotBeReadEndsItsProfile(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n");
        $info = self::info($this->path);
        $this->follow($converter);
        $this->lock();

        \iterator_to_array($converter->follow($info), false);
        $readyAtOnce = $converter->isReady($info);
        $this->now += 20.0;

        Assert::same($readyAtOnce, false);
        Assert::same($converter->isReady($info), true);
        Assert::same(\iterator_to_array($converter->convert($info), false)[0]->payload->getProfile()->peaks->ct, 1);
        Assert::string($this->output->fetch())->contains('phpspy: trace.txt can not be read.');
    }

    public function testTraceReadableAgainGoesOnWhereItsProfileEnded(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n");
        $info = self::info($this->path);
        $this->follow($converter);
        $this->lock();
        \iterator_to_array($converter->follow($info), false);
        \iterator_to_array($converter->convert($info), false);
        \chmod($this->path, 0644);
        $converter->forget($info->path);

        $this->write("0 b /x:1\n\n", append: true);
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 1);
        Assert::same($frames[0]->payload->getProfile()->calls->functions(), ['b']);
    }

    public function testSettledEndLeavesOutTheMetadataOfASampleToCome(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n# trace_ts = 1.0\n");
        $this->follow($converter);
        $this->now += 20.0;
        $this->convert($converter);

        $this->write("0 b /x:1\n\n0 b /x:1\n# trace_ts = 2.0\n\n0 b /x:1\n# trace_ts = 3.0\n\n", append: true);
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 3);
        Assert::same($frames[0]->payload->getProfile()->metadata['period'] ?? null, 1.0);
    }

    public function testTraceRewrittenAsTextOfALongFirstLineEndsItsProfileQuietly(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n");
        $this->follow($converter);

        $this->write(\str_repeat('x', 5000));
        $frames = $this->follow($converter);

        Assert::count($frames, 1);
        Assert::same($this->output->fetch(), '');
    }

    public function testTraceRewrittenWithItsFirstRecordNotEndedStartsWhenItIs(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n0 a /x:1\n\n");
        $this->follow($converter);

        $this->write('0 b /x');
        $ended = $this->follow($converter);
        $this->write("0 b /x:1\n\n");
        $started = $this->follow($converter);

        Assert::count($ended, 1);
        Assert::same($converter->validate(self::info($this->path)), true);
        Assert::count($started, 1);
        Assert::instanceOf($started[0], InterimFrame::class);
    }

    /**
     * A trace written anew before its first sample is complete: the bytes read tell it.
     */
    public function testAnchorBeforeTheFirstSampleTellsTheFileByTheBytesRead(): void
    {
        $handle = \fopen('php://memory', 'w+b');
        \fwrite($handle, "0 a /x:1\n");
        $anchor = TraceAnchor::take($handle, 0, 9);

        \ftruncate($handle, 0);
        \fseek($handle, 0);
        \fwrite($handle, "0 b /x:1\n");

        Assert::false($anchor->continues($handle));
    }

    public function testFileShorterThanTheAnchorDoesNotGoOn(): void
    {
        $handle = \fopen('php://memory', 'w+b');
        \fwrite($handle, "0 a /x:1\n\n0 a /x:1\n\n");
        $anchor = TraceAnchor::take($handle, 20);
        $goesOn = $anchor->continues($handle);

        \ftruncate($handle, 10);

        Assert::true($goesOn);
        Assert::false($anchor->continues($handle));
    }

    public function testTraceRewrittenAsOtherTextEndsItsProfileQuietly(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n");
        $this->follow($converter);

        $this->write(\str_repeat("a log line\n", 10));
        $frames = $this->follow($converter);

        Assert::count($frames, 1);
        Assert::false($frames[0] instanceof InterimFrame);
        Assert::same($this->output->fetch(), '');
    }

    public function testProfileGrowsWithTheTraceAndEndsWhenItStaysUnchanged(): void
    {
        $converter = $this->converter();
        [$head, $tail] = self::halves();
        $this->write($head);

        $first = $this->follow($converter);
        $this->now += 10.0;
        $this->write($tail, append: true);
        $second = $this->follow($converter);
        $ready = $converter->isReady(self::info($this->path));
        $this->now += 10.0;
        $final = $this->convert($converter);

        Assert::count($first, 1);
        Assert::instanceOf($first[0], InterimFrame::class);
        Assert::count($second, 1);
        Assert::same($ready, false);
        Assert::count($final, 1);
        Assert::false($final[0] instanceof InterimFrame);
        $uuid = $first[0]->payload->getProfile()->uuid;
        Assert::same($second[0]->payload->getProfile()->uuid, $uuid);
        Assert::same($final[0]->payload->getProfile()->uuid, $uuid);
        Assert::same($first[0]->replaceKey(), $uuid);
        Assert::null($final[0]->replaceKey());
        Assert::true($first[0]->payload->getProfile()->peaks->ct < 88);
        Assert::same($final[0]->payload->getProfile()->peaks->ct, 88);
        Assert::same($final[0]->payload->getProfile()->metadata['filename'], 'trace.txt');
    }

    public function testUpdatesWaitForTheInterval(): void
    {
        $converter = $this->converter();
        [$head, $tail] = self::halves();
        $this->write($head);
        $this->follow($converter);

        $this->now += 1.0;
        $this->write($tail, append: true);

        Assert::same($this->follow($converter), []);
    }

    public function testProfileEndsWithTheLastSamplesNotShownYet(): void
    {
        $converter = $this->converter();
        [$head, $tail] = self::halves();
        $this->write($head);
        $this->follow($converter);
        $this->write($tail, append: true);
        $this->follow($converter);

        $this->now += 20.0;
        $final = $this->convert($converter);

        Assert::same($final[0]->payload->getProfile()->peaks->ct, 88);
    }

    public function testTraceWrittenAnewEndsTheProfileAndStartsAnother(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n0 a /x:1\n\n");
        $old = $this->follow($converter);

        $this->write("0 b /x:1\n\n");
        $frames = $this->follow($converter);

        Assert::count($frames, 2);
        Assert::false($frames[0] instanceof InterimFrame);
        Assert::same($frames[0]->payload->getProfile()->uuid, $old[0]->payload->getProfile()->uuid);
        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 2);
        Assert::instanceOf($frames[1], InterimFrame::class);
        Assert::notSame($frames[1]->payload->getProfile()->uuid, $old[0]->payload->getProfile()->uuid);
        Assert::same($frames[1]->payload->getProfile()->peaks->ct, 1);
    }

    public function testTraceThatGoesOnAfterItsEndStartsAProfileOfTheNewSamples(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n0 a /x:1\n\n");
        $first = $this->follow($converter);
        $this->now += 20.0;
        $this->convert($converter);

        $this->write("0 b /x:1\n\n", append: true);
        $frames = $this->follow($converter);

        Assert::count($frames, 1);
        Assert::notSame($frames[0]->payload->getProfile()->uuid, $first[0]->payload->getProfile()->uuid);
        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 1);
    }

    public function testTracePausedInTheMiddleOfASampleGoesOnFromItsStart(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n\n0 b /x:1\n");
        $this->follow($converter);
        $this->now += 20.0;
        $this->convert($converter);

        $this->write("1 c /x:1\n\n0 d /x:1\n\n", append: true);
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 2);
        $functions = $frames[0]->payload->getProfile()->calls->functions();
        \sort($functions);
        Assert::same($functions, ['b', 'c', 'd', 'main()']);
    }

    public function testTraceWrittenAnewWithTheSameEndIsToldByItsStart(): void
    {
        $converter = $this->converter();
        $samples = \str_repeat("0 a /x:1\n\n", 10);
        $this->write("0 x /x:1\n\n" . $samples);
        $old = $this->follow($converter);

        $this->write("0 y /x:1\n\n" . $samples);
        $frames = $this->follow($converter);

        Assert::count($frames, 2);
        Assert::same($frames[0]->payload->getProfile()->uuid, $old[0]->payload->getProfile()->uuid);
        Assert::notSame($frames[1]->payload->getProfile()->uuid, $old[0]->payload->getProfile()->uuid);
    }

    /**
     * A file put over the path, as by a rename, starts with the same bytes when it is of the same idle loop.
     */
    public function testTraceReplacedAtItsPathIsReadFromItsStart(): void
    {
        $converter = $this->converter();
        $samples = \str_repeat("0 a /x:1\n\n", 10);
        $this->write($samples);
        $this->follow($converter);
        $this->now += 20.0;
        $this->convert($converter);

        \file_put_contents($this->dir . '/new.txt', $samples . $samples);
        \rename($this->dir . '/new.txt', $this->path);
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 20);
    }

    public function testWithoutEventConsumersTheProfileIsBuiltOnlyAtTheEnd(): void
    {
        $converter = $this->converter(consumers: new EventConsumers(false));
        $this->write("0 a /x:1\n\n");

        $interim = $this->follow($converter);
        $this->now += 20.0;
        $final = $this->convert($converter);

        Assert::same($interim, []);
        Assert::same($final[0]->payload->getProfile()->peaks->ct, 1);
    }

    public function testFailedBuildIsNotRetriedAtTheEnd(): void
    {
        $config = new Config();
        $config->period = 1e12;
        $converter = $this->converter(config: $config);
        $this->write("0 a /x:1\n\n");

        $frames = [...$this->follow($converter), ...$this->convert($converter)];

        Assert::same($frames, []);
        Assert::same(\substr_count($this->output->fetch(), 'phpspy: trace.txt is'), 1);
    }

    public function testProfileOverALimitEndsAndTheNextGoesOn(): void
    {
        $converter = $this->converter(new ProfileBuilder(maxSamples: 2));
        $this->write("0 a /x:1\n\n0 b /x:1\n\n0 c /x:1\n\n");

        $first = $this->follow($converter);
        $this->now += 10.0;
        $next = $this->follow($converter);

        Assert::count($first, 1);
        Assert::false($first[0] instanceof InterimFrame);
        Assert::same($first[0]->payload->getProfile()->peaks->ct, 2);
        Assert::count($next, 1);
        Assert::instanceOf($next[0], InterimFrame::class);
        Assert::same($next[0]->payload->getProfile()->calls->functions(), ['c']);
        Assert::notSame($next[0]->payload->getProfile()->uuid, $first[0]->payload->getProfile()->uuid);
        Assert::same($this->output->fetch(), '');
    }

    public function testTraceOfASampleTooDeepEndsAndIsNotReadAgain(): void
    {
        $converter = $this->converter(new ProfileBuilder(maxDepth: 1));
        $this->write("0 a /x:1\n\n0 a /x:1\n1 b /x:1\n\n");

        $this->follow($converter);
        $ready = $converter->isReady(self::info($this->path));
        $final = $this->convert($converter);
        $this->write("0 a /x:1\n\n", append: true);
        $after = $this->follow($converter);

        Assert::same($ready, true);
        Assert::same($final[0]->payload->getProfile()->peaks->ct, 1);
        Assert::same($after, []);
        Assert::string($this->output->fetch())->contains('phpspy: trace.txt is no longer read: A sample has more than 1 frames.');
    }

    public function testTracesPastTheLimitWaitForOthersToEnd(): void
    {
        $converter = $this->converter();
        $files = [];
        for ($i = 0; $i <= Phpspy::MAX_TRACES; ++$i) {
            \file_put_contents($path = "{$this->dir}/t$i.txt", "0 a /x:1\n\n");
            $files[] = self::info($path);
        }
        foreach (\array_slice($files, 0, Phpspy::MAX_TRACES) as $file) {
            \iterator_to_array($converter->follow($file), false);
        }

        $waiting = \iterator_to_array($converter->follow($files[Phpspy::MAX_TRACES]), false);
        $this->now += 20.0;
        $waitingIsReady = $converter->isReady($files[Phpspy::MAX_TRACES]);
        \iterator_to_array($converter->convert($files[0]), false);
        $converter->forget($files[0]->path);
        $started = \iterator_to_array($converter->follow($files[Phpspy::MAX_TRACES]), false);

        Assert::same($waiting, []);
        Assert::false($waitingIsReady);
        Assert::string($this->output->fetch())->contains(\sprintf('phpspy: t%d.txt waits', Phpspy::MAX_TRACES));
        Assert::count($started, 1);
    }

    public function testWaitingFileRewrittenAsOtherTextWaitsNoMore(): void
    {
        $converter = $this->converter();
        $files = [];
        for ($i = 0; $i <= Phpspy::MAX_TRACES; ++$i) {
            \file_put_contents($path = "{$this->dir}/t$i.txt", "0 a /x:1\n\n");
            \touch($path, (int) $this->now);
            $files[] = self::info($path);
        }
        foreach ($files as $file) {
            \iterator_to_array($converter->follow($file), false);
        }
        $last = $files[Phpspy::MAX_TRACES]->path;

        \file_put_contents($last, \str_repeat("a log line\n", 500));
        \touch($last, (int) $this->now);
        \iterator_to_array($converter->follow(self::info($last)), false);
        $this->now += 20.0;

        Assert::true($converter->isReady(self::info($last)));
    }

    public function testNextProfileKeepsThePeriodMeasuredBefore(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\n# trace_ts = 1.0\n\n0 a /x:1\n# trace_ts = 2.0\n\n0 a /x:1\n# trace_ts = 3.0\n\n");
        $this->follow($converter);
        $this->now += 20.0;
        $this->convert($converter);

        $this->write("0 b /x:1\n# trace_ts = 30.0\n\n", append: true);
        $frames = $this->follow($converter);

        Assert::same($frames[0]->payload->getProfile()->peaks->ct, 1);
        Assert::same($frames[0]->payload->getProfile()->metadata['period'] ?? null, 1.0);
    }

    public function testTraceOfNoPhpspyTextIsSkipped(): void
    {
        $converter = $this->converter();
        $this->write("0 a /x:1\nnot a frame\n\n");

        $frames = [...$this->follow($converter), ...$this->convert($converter)];

        Assert::same($frames, []);
        Assert::string($this->output->fetch())->contains('phpspy: trace.txt is skipped: Line 2 is not a phpspy frame');
    }

    public function testOldTraceIsReadyUnread(): void
    {
        $this->write("0 a /x:1\n\n");
        $this->now += 20.0;

        Assert::same($this->converter()->isReady(self::info($this->path)), true);
    }

    public function testConfiguredPeriodMeasuresTheTime(): void
    {
        $config = new Config();
        $config->period = 0.01;
        $this->write("0 a /x:1\n\n0 a /x:1\n\n");

        $frames = $this->follow($this->converter(config: $config));

        Assert::same($frames[0]->payload->getProfile()->peaks->wt, 20_000);
    }

    public function testInvalidConfiguredPeriodIsIgnoredWithWarning(): void
    {
        $config = new Config();
        $config->period = -1.0;
        $this->write("0 a /x:1\n\n");

        $frames = $this->follow($this->converter(config: $config));

        Assert::same($frames[0]->payload->getProfile()->peaks->wt, 0);
        Assert::string($this->output->fetch())->contains('TRAP_PHPSPY_PERIOD is not a positive number');
    }

    #[BeforeTest]
    public function createDir(): void
    {
        $this->dir = \sys_get_temp_dir() . '/' . \uniqid('trap-phpspy-', true);
        \mkdir($this->dir);
        $this->path = $this->dir . '/trace.txt';
        $this->now = (float) self::WRITTEN;
        $this->output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);
    }

    #[AfterTest]
    public function removeDir(): void
    {
        \is_file($this->path) and \chmod($this->path, 0644);
        \array_map(\unlink(...), (array) \glob($this->dir . '/*'));
        \rmdir($this->dir);
    }

    /**
     * @return array{string, string} The stub cut between samples.
     */
    private static function halves(): array
    {
        $text = (string) \file_get_contents(self::STUB);
        $half = (int) \strpos($text, "\n\n", \intdiv(\strlen($text), 2)) + 2;

        return [\substr($text, 0, $half), \substr($text, $half)];
    }

    private static function info(string $path): FileInfo
    {
        \clearstatcache(true, $path);
        return FileInfo::fromSplFileInfo(new \SplFileInfo($path));
    }

    private function converter(
        ?ProfileBuilder $builder = null,
        Config $config = new Config(),
        ?EventConsumers $consumers = null,
        BuildLock $lock = new BuildLock(),
    ): Phpspy {
        return new Phpspy(
            $config,
            new Logger($this->output),
            $builder ?? new ProfileBuilder(),
            $lock,
            fn(): float => $this->now,
            $consumers,
        );
    }

    /**
     * Makes the trace unreadable, or skips the test where it stays readable: on Windows, or for root.
     */
    private function lock(): void
    {
        \chmod($this->path, 0);
        \clearstatcache(true, $this->path);
        \is_readable($this->path) and throw new SkipTest('The file stays readable: Windows, or root.');
    }

    private function write(string $text, bool $append = false): void
    {
        \file_put_contents($this->path, $text, $append ? \FILE_APPEND : 0);
        \touch($this->path, (int) $this->now);
    }

    /**
     * @return list<Frame>
     */
    private function follow(Phpspy $converter): array
    {
        return \iterator_to_array($converter->follow(self::info($this->path)), false);
    }

    /**
     * @return list<Frame>
     */
    private function convert(Phpspy $converter): array
    {
        $frames = \iterator_to_array($converter->convert(self::info($this->path)), false);
        $converter->forget(self::info($this->path)->path);

        return $frames;
    }
}
