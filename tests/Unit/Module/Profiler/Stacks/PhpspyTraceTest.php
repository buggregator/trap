<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Stacks;

use Buggregator\Trap\Module\Profiler\Compaction\Nodes;
use Buggregator\Trap\Module\Profiler\Stacks\PhpspyTrace;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileFull;
use Buggregator\Trap\Module\Profiler\Stacks\SamplingPeriod;
use Buggregator\Trap\Module\Profiler\Struct\Branch;
use Buggregator\Trap\Module\Profiler\Struct\Edge;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(PhpspyTrace::class)]
#[Covers(Nodes::class)]
#[Covers(SamplingPeriod::class)]
#[Covers(ProfileBuilder::class)]
#[Test]
final class PhpspyTraceTest
{
    private const STUB_DIR = __DIR__ . '/../../../../Stub';

    #[DataSet(['phpspy/default', 7])]
    #[DataSet(['phpspy/chunked', 1000])]
    #[DataSet(['phpspy/single', 4096])]
    #[DataSet(['reli/opcode', 333])]
    public function testTraceReadInPiecesMakesTheProfileOfTheWholeText(string $name, int $piece): void
    {
        $text = (string) \file_get_contents(self::STUB_DIR . "/$name.txt");
        $builder = new ProfileBuilder();
        $trace = $builder->phpspyTrace();
        foreach (\str_split($text, $piece) as $chunk) {
            $trace->read($chunk);
        }

        $profile = $builder->phpspySnapshot($trace, new \DateTimeImmutable());

        Assert::same(self::paths($profile), self::paths($builder->phpspy($text)));
    }

    public function testSnapshotLeavesTheTraceToReadOn(): void
    {
        $text = (string) \file_get_contents(self::STUB_DIR . '/phpspy/default.txt');
        $half = \strpos($text, "\n\n", \intdiv(\strlen($text), 2)) + 2;
        $builder = new ProfileBuilder(maxNodes: 50);
        $trace = $builder->phpspyTrace();

        $trace->read(\substr($text, 0, $half));
        $first = $builder->phpspySnapshot($trace, new \DateTimeImmutable());
        $trace->read(\substr($text, $half));
        $whole = $builder->phpspySnapshot($trace, new \DateTimeImmutable());

        Assert::true($first->peaks->ct < $whole->peaks->ct);
        Assert::same($whole->peaks->ct, 88);
        Assert::same(self::paths($whole), self::paths($builder->phpspy($text)));
    }

    public function testFunctionInASecondFileIsToldApartFromThen(): void
    {
        $builder = new ProfileBuilder();
        $trace = $builder->phpspyTrace();

        $trace->read("0 f <internal>:-1\n\n0 f /a.php:1\n\n");
        $merged = $builder->phpspySnapshot($trace, new \DateTimeImmutable());
        $trace->read("0 f /b.php:1\n\n");
        $apart = $builder->phpspySnapshot($trace, new \DateTimeImmutable());

        Assert::same(self::paths($merged), ['/f' => 2]);
        Assert::same(self::paths($apart), ['/main()' => 3, '/main()/f' => 1, '/main()/f (/a.php)' => 1, '/main()/f (/b.php)' => 1]);
    }

    public function testLineIsReadWhenItsLineBreakComes(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();

        $trace->read("0 f /a.php:1\n\n0 g /a.ph");
        Assert::same($trace->samples(), 1);
        $trace->read("p:1\n");
        Assert::same($trace->samples(), 1);
        $trace->read("\n");

        Assert::same($trace->samples(), 2);
    }

    public function testReadOverLimitKeepsTheSamplesBefore(): void
    {
        $builder = new ProfileBuilder(maxSamples: 2);
        $trace = $builder->phpspyTrace();

        try {
            $trace->read("0 a /x:1\n\n0 b /x:1\n\n0 c /x:1\n\n");
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'The trace has more than 2 samples.');
        }

        Assert::same($trace->samples(), 2);
        Assert::same(self::paths($builder->phpspySnapshot($trace, new \DateTimeImmutable())), [
            '/main()' => 2,
            '/main()/a' => 1,
            '/main()/b' => 1,
        ]);
    }

    public function testSampleOverFunctionLimitAddsNoFunction(): void
    {
        $builder = new ProfileBuilder(maxFunctions: 2);
        $trace = $builder->phpspyTrace();

        try {
            $trace->read("0 a /x:1\n\n0 b /x:1\n1 c /x:1\n\n");
        } catch (\InvalidArgumentException) {
        }

        Assert::same($trace->names()[0], ['a']);
    }

    #[DataSet([new ProfileBuilder(maxSamples: 1), "0 a /x:1\n\n0 a /x:1\n\n"], 'samples')]
    #[DataSet([new ProfileBuilder(maxFrames: 1), "0 a /x:1\n\n0 a /x:1\n\n"], 'frames')]
    #[DataSet([new ProfileBuilder(maxRecords: 2), "0 a /x:1\n\n0 a /x:1\n\n"], 'lines')]
    #[DataSet([new ProfileBuilder(maxFunctions: 1), "0 a /x:1\n\n0 b /x:1\n\n"], 'functions')]
    public function testLimitOfTheProfileTellsTheProfileIsFull(ProfileBuilder $builder, string $text): never
    {
        $trace = $builder->phpspyTrace();

        Expect::exception(ProfileFull::class);

        $trace->read($text);
    }

    public function testSampleTooDeepIsNoLimitOfTheProfile(): void
    {
        $trace = (new ProfileBuilder(maxDepth: 1))->phpspyTrace();

        try {
            $trace->read("0 a /x:1\n1 b /x:1\n\n");
        } catch (\InvalidArgumentException $e) {
        }

        Assert::false(($e ?? null) instanceof ProfileFull);
        Assert::true(isset($e));
    }

    public function testFailedTraceTakesNoMoreText(): never
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        try {
            $trace->read("not a frame\n");
        } catch (\InvalidArgumentException) {
        }

        Expect::exception(\LogicException::class);

        $trace->read("0 a /x:1\n\n");
    }

    public function testLongLineReadInPiecesFailsPastTheLimit(): never
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        $trace->read(\str_repeat('a', PhpspyTrace::MAX_LINE));

        Expect::exception(\InvalidArgumentException::class)->withMessage('Line 1 is longer than 16777216 bytes.');

        $trace->read('a');
    }

    public function testUnfinishedLineOverLimitFails(): never
    {
        $trace = (new ProfileBuilder())->phpspyTrace();

        Expect::exception(\InvalidArgumentException::class)->withMessage('Line 1 is longer than 16777216 bytes.');

        $trace->read(\str_repeat('a', PhpspyTrace::MAX_LINE + 1));
    }

    public function testPeriodIsMeasuredByTheTimestampsOfTheSamples(): void
    {
        $profile = (new ProfileBuilder())->phpspy((string) \file_get_contents(self::STUB_DIR . '/phpspy/single.txt'));

        // Recorded with `-H 199`
        Assert::float($profile->metadata['period'])->greaterThan(0.004)->lessThan(0.007);
        Assert::true($profile->peaks->wt > 0);
    }

    public function testPeriodIsMeasuredForEachProcess(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();

        $trace->read(
            "0 a /x:1\n# trace_ts = 100.00\n# pid = 1\n\n"
            . "0 a /x:1\n# trace_ts = 100.01\n# pid = 2\n\n"
            . "0 a /x:1\n# trace_ts = 100.10\n# pid = 1\n\n"
            . "0 a /x:1\n# trace_ts = 100.11\n# pid = 2\n\n",
        );

        Assert::float($trace->period())->greaterThan(0.0999)->lessThan(0.1001);
    }

    public function testPeriodLeavesOutThePausesOfAProcess(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = '';
        foreach ([0.0, 0.01, 0.02, 0.03, 10.0, 10.01, 10.02, 10.03] as $at) {
            $text .= \sprintf("0 a /x:1\n# trace_ts = %.6F\n\n", 100.0 + $at);
        }

        $trace->read($text);

        Assert::float($trace->period())->greaterThan(0.0099)->lessThan(0.0101);
    }

    /**
     * phpspy skips the ticks while the process runs no PHP: most times between samples are several periods.
     */
    #[DataSet([0.5])]
    #[DataSet([0.1])]
    #[DataSet([0.01])]
    #[DataSet([0.005])]
    public function testPeriodOfAProcessRunningPhpPartOfTheTime(float $share): void
    {
        \mt_srand(42);
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = '';
        for ($tick = 0, $samples = 0; $samples < 2000; ++$tick) {
            if (\mt_rand() / \mt_getrandmax() < $share) {
                $text .= \sprintf("0 a /x:1\n# trace_ts = %.6F\n\n", 100.0 + $tick * 0.0101 + \mt_rand(0, 100) / 1e6);
                ++$samples;
            }
        }

        $trace->read($text);

        Assert::float($trace->period())->greaterThan(0.0099)->lessThan(0.0103);
    }

    /**
     * The time a sample takes varies, so the times between samples spread around the period, below it too.
     */
    #[DataSet([0.0101])]
    #[DataSet([0.002])]
    #[DataSet([0.001])]
    public function testPeriodIsTheMeanOfTimesSpreadAroundIt(float $period): void
    {
        \mt_srand(7);
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = '';
        $at = 100.0;
        for ($i = 0; $i < 2000; ++$i) {
            $at += $period + \mt_rand(-400, 400) / 1e6;
            $text .= \sprintf("0 a /x:1\n# trace_ts = %.6F\n\n", $at);
        }

        $trace->read($text);

        Assert::float($trace->period())->greaterThan($period * 0.98)->lessThan($period * 1.02);
    }

    public function testChunkedSampleKeepsItsTimestampAndPidOfDifferentChunks(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = '';
        for ($i = 0; $i < 20; ++$i) {
            foreach ([1 => 0.0, 2 => 0.005] as $pid => $shift) {
                $id = 2 * $i + $pid;
                $text .= \sprintf(
                    "0 a /x:1\n# trace_ts = %.6F\n# trace_id = %d.0~\n\n# pid = %d\n# trace_id = %d.1!\n\n",
                    100.0 + $i * 0.01 + $shift,
                    $id,
                    $pid,
                    $id,
                );
            }
        }

        $trace->read($text);

        Assert::same($trace->samples(), 40);
        Assert::float($trace->period())->greaterThan(0.0099)->lessThan(0.0101);
    }

    public function testSettledIsTheEndOfTheLastCompleteSample(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();

        $trace->read("0 a /x:1\n\n0 b /x:1\n1 c /x");

        Assert::same($trace->settled(), 10);
    }

    public function testSampleWithALostLastChunkDoesNotHoldTheSettledEnd(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = "0 a /x:1\n# trace_id = 1.0~\n\n0 b /x:1\n\n";

        $trace->read($text);

        Assert::same($trace->samples(), 1);
        Assert::same($trace->settled(), \strlen($text));
    }

    public function testChunksOfASampleLongUnfinishedAreDropped(): void
    {
        $trace = (new ProfileBuilder(maxDepth: 1))->phpspyTrace();
        $text = '';
        // Each lost sample leaves a frame; ten frames may wait at most
        for ($i = 0; $i < 12; ++$i) {
            $text .= "0 lost /x:1\n# trace_id = $i.0~\n\n" . \str_repeat("0 a /x:1\n\n", 1001);
        }

        $trace->read($text);

        Assert::same($trace->samples(), 12 * 1001);
    }

    public function testPeriodTakesTheProcessesSeenLast(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();
        $text = '';
        // Processes that come and go, each seen once, then two seen often
        for ($pid = 10; $pid < 5000; ++$pid) {
            $text .= "0 a /x:1\n# trace_ts = 1.0\n# pid = $pid\n\n";
        }
        for ($i = 0; $i < 10; ++$i) {
            foreach ([1, 2] as $pid) {
                $text .= \sprintf("0 a /x:1\n# trace_ts = %.2F\n# pid = %d\n\n", 100.0 + $i * 0.01, $pid);
            }
        }

        $trace->read($text);

        Assert::float($trace->period())->greaterThan(0.0099)->lessThan(0.0101);
    }

    public function testGivenPeriodWinsOverTheMeasuredOne(): void
    {
        $profile = (new ProfileBuilder())->phpspy(
            "0 a /x:1\n# trace_ts = 1.0\n\n0 a /x:1\n# trace_ts = 2.0\n\n",
            period: 0.5,
        );

        Assert::same($profile->metadata['period'], 0.5);
        Assert::same($profile->peaks->wt, 1_000_000);
    }

    public function testTraceWithOneTimestampHasNoPeriod(): void
    {
        $trace = (new ProfileBuilder())->phpspyTrace();

        $trace->read("0 a /x:1\n# trace_ts = 1.0\n\n0 a /x:1\n\n");

        Assert::null($trace->period());
    }

    #[DataSet(["0 a /x:1\n", true], 'frame')]
    #[DataSet(["\n0 a /x:1\t1 b /x:2\t\n", true], 'single line after a blank one')]
    #[DataSet(["# varname = 1\n", true], 'metadata')]
    #[DataSet(["# varpeek i@/app/a.php:1 = 1\n", true], 'peek of -e')]
    #[DataSet(["# glopeek x = 1\n", true], 'peek of -g')]
    #[DataSet(["# mem 2097152 4194304\n", true], 'memory of -m')]
    #[DataSet(["# Title of a document\n", false], 'markdown heading')]
    #[DataSet(["<?php echo 1;\n", false], 'text')]
    #[DataSet(["main;foo 3\n", false], 'collapsed stacks')]
    #[DataSet(['0 a /x:1', null], 'first record not ended')]
    #[DataSet(['', null], 'empty')]
    public function testTellsTraceByItsFirstRecord(string $head, ?bool $expected): void
    {
        Assert::same(PhpspyTrace::starts($head), $expected);
    }

    /**
     * @return array<string, int> Samples by call paths.
     */
    private static function paths(Profile $profile): array
    {
        $paths = self::branches($profile->tree()->root);
        \ksort($paths);

        return $paths;
    }

    /**
     * @param array<array-key, Branch<Edge>> $branches
     *
     * @return array<string, int>
     */
    private static function branches(array $branches, string $prefix = ''): array
    {
        $paths = [];
        foreach ($branches as $branch) {
            $path = "$prefix/{$branch->item->callee}";
            $paths[$path] = ($paths[$path] ?? 0) + $branch->item->cost->ct;
            foreach (self::branches($branch->children, $path) as $child => $count) {
                $paths[$child] = ($paths[$child] ?? 0) + $count;
            }
        }

        return $paths;
    }
}
