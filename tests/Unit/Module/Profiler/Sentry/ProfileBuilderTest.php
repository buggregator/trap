<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Sentry;

use Buggregator\Trap\Module\Profiler\Sentry\ProfileBuilder;
use Buggregator\Trap\Module\Profiler\Speedscope\ProfileBuilder as SpeedscopeBuilder;
use Buggregator\Trap\Module\Profiler\Struct\Branch;
use Buggregator\Trap\Module\Profiler\Struct\Edge;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Module\Profiler\Struct\Tree;
use Buggregator\Trap\Module\Sentry\Http\SentryTrap\EnvelopeParser;
use Nyholm\Psr7\Stream;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Covers(ProfileBuilder::class)]
#[Test]
final class ProfileBuilderTest
{
    /** Frames: 0 main.php, 1 a, 2 a closure of lib.php. Stacks are listed from the leaf. */
    private const FRAMES = [
        ['function' => 'main.php'],
        ['function' => 'a', 'filename' => '/app/a.php'],
        ['filename' => 'lib.php', 'lineno' => 7],
    ];

    public function testBuildsProfileTheSdkRecorded(): void
    {
        $envelope = EnvelopeParser::parse(Stream::create(\file_get_contents(__DIR__ . '/../../../../Stub/sentry-profile.envelope')));
        $item = $envelope->items[1]->payload;
        \assert(\is_array($item));

        $profile = self::builder()->createProfile($item, new \DateTimeImmutable());

        \assert($profile !== null);
        // The file-scope code of `/t.php` is the `main()` root; a sample lasts until the next one
        $request = self::shape($profile->tree())['main():99375:9']['handleRequest:99375:9'] ?? null;
        Assert::same(\array_keys($request ?? []), ['fib:30297:3', 'hashWork:48267:4', 'sortWork:20811:2']);
        Assert::same($profile->peaks->ct, 9);
        Assert::same([$profile->peaks->cpu, $profile->peaks->mu, $profile->peaks->pmu], [0, 0, 0]);
        $functions = [];
        foreach ($profile->calls as $edge) {
            $functions[] = $edge->calleeId;
        }
        foreach (['handleRequest', 'fib', 'fib@1', 'fib@19', 'hashWork', 'sortWork'] as $function) {
            Assert::true(\in_array($function, $functions, true), $function);
        }
        Assert::same($profile->date->getTimestamp(), 1796624375);
        Assert::same(\array_intersect_key($profile->metadata, \array_flip([
            'app_name', 'source', 'sampled', 'samples', 'period_ns', 'trace_id', 'transaction_id', 'transaction',
        ])), [
            'app_name' => 'GET /report',
            'source' => 'sentry',
            'sampled' => true,
            'samples' => 9,
            'period_ns' => 11041532,
            'trace_id' => '66a71c16b1df4c9eb325b23c14e80243',
            'transaction_id' => 'c071a06fa18d443b8485d1c1e406e715',
            'transaction' => 'GET /report',
        ]);
        Assert::same($profile->tags, [
            'sentry.trace_id' => '66a71c16b1df4c9eb325b23c14e80243',
            'sentry.transaction_id' => 'c071a06fa18d443b8485d1c1e406e715',
            'environment' => 'local',
            'release' => '1.0.0',
            'platform' => 'php',
        ]);
    }

    public function testSampleLastsUntilTheNextOneAndTheLastOneForTheMeanInterval(): void
    {
        $profile = self::build([[1, 0], [2, 1, 0]], [
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 1_000_000],
            ['stack_id' => 1, 'thread_id' => '0', 'elapsed_since_start_ns' => 4_000_000],
            ['stack_id' => 1, 'thread_id' => '0', 'elapsed_since_start_ns' => 5_000_000],
        ]);

        \assert($profile !== null);
        Assert::same(self::shape($profile->tree()), [
            'main.php:6000:3' => ['a:6000:3' => ['lib.php:7:3000:2' => []]],
        ]);
        Assert::same([$profile->metadata['samples'], $profile->metadata['period_ns']], [3, 2_000_000]);
        Assert::same($profile->metadata['app_name'], 'Sentry profile');
    }

    public function testReadsElapsedAndThreadsAsStringsOrNumbersInAnyOrder(): void
    {
        $profile = self::build([[1, 1, 1, 0]], [
            ['stack_id' => 0, 'thread_id' => 0, 'elapsed_since_start_ns' => '10000'],
            ['stack_id' => 0, 'thread_id' => 0, 'elapsed_since_start_ns' => '20'],
        ]);

        \assert($profile !== null);
        Assert::same(self::shape($profile->tree()), [
            // 9980 ns twice, rounded to microseconds after summing
            'main.php:20:2' => ['a:20:2' => ['a:20:2' => ['a:20:2' => []]]],
        ]);
        Assert::same($profile->metadata['period_ns'], 9980);
    }

    public function testSkipsOtherThreadsAndUnknownStacks(): void
    {
        $profile = self::build([[1, 0], [9, 2, 0]], [
            ['stack_id' => 0, 'thread_id' => '1', 'elapsed_since_start_ns' => 0],
            ['stack_id' => 7, 'thread_id' => '0', 'elapsed_since_start_ns' => 1000],
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 2000],
            ['stack_id' => 1, 'thread_id' => '0', 'elapsed_since_start_ns' => 3000],
            ['stack_id' => 1, 'thread_id' => '0', 'elapsed_since_start_ns' => 'soon'],
        ]);

        \assert($profile !== null);
        // The unknown frame 9 of the second stack is left out
        Assert::same(self::shape($profile->tree()), [
            'main.php:2:2' => ['a:1:1' => [], 'lib.php:7:1:1' => []],
        ]);
    }

    public function testTakesTheFirstThreadSampledWithoutTheTransactionOne(): void
    {
        $item = self::item([[1, 0], [2, 0]], [
            ['stack_id' => 0, 'thread_id' => '7', 'elapsed_since_start_ns' => 0],
            ['stack_id' => 1, 'thread_id' => '8', 'elapsed_since_start_ns' => 500],
            ['stack_id' => 0, 'thread_id' => '7', 'elapsed_since_start_ns' => 1000],
        ]);
        unset($item['transaction']['active_thread_id']);

        $profile = self::builder()->createProfile($item, new \DateTimeImmutable());

        \assert($profile !== null);
        Assert::same(self::shape($profile->tree()), ['main.php:2:2' => ['a:2:2' => []]]);
    }

    public function testSamplesTakenAtOnceCountOnce(): void
    {
        $profile = self::build([[1, 0]], [
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 0],
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 2000],
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 2000],
        ]);
        $instant = self::build([[1, 0]], [
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 5],
            ['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 5],
        ]);

        Assert::same([$profile?->peaks->ct, $profile?->metadata['samples']], [2, 2]);
        Assert::null($instant);
    }

    public function testOneSampleMakesNoProfile(): void
    {
        Assert::null(self::build([[1, 0]], [['stack_id' => 0, 'thread_id' => '0', 'elapsed_since_start_ns' => 5]]));
    }

    public function testTakesTheDateOfTheProfile(): void
    {
        $item = self::item([[0]], [
            ['stack_id' => 0, 'elapsed_since_start_ns' => 0],
            ['stack_id' => 0, 'elapsed_since_start_ns' => 1000],
        ]);
        $now = new \DateTimeImmutable('@1000');

        $dated = self::builder()->createProfile($item + ['timestamp' => '2026-12-07T06:19:35.351+00:00'], $now);
        $undated = self::builder()->createProfile($item + ['timestamp' => 'tomorrow'], $now);

        Assert::same($dated?->date->getTimestamp(), 1796624375);
        Assert::same($undated?->date->getTimestamp(), 1000);
    }

    public function testRejectsWhatIsNotASampledProfile(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('No `profile.stacks` list in the item.');

        self::builder()->createProfile(['profile' => ['frames' => [], 'samples' => []]], new \DateTimeImmutable());
    }

    public function testRejectsAnotherVersion(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported profile version: `2`.');

        self::builder()->createProfile(['version' => '2'] + self::item([], []), new \DateTimeImmutable());
    }

    private static function builder(): ProfileBuilder
    {
        return new ProfileBuilder(new SpeedscopeBuilder());
    }

    private static function build(array $stacks, array $samples): ?Profile
    {
        return self::builder()->createProfile(self::item($stacks, $samples), new \DateTimeImmutable());
    }

    private static function item(array $stacks, array $samples): array
    {
        return [
            'version' => '1',
            'transaction' => ['active_thread_id' => '0'],
            'profile' => ['frames' => self::FRAMES, 'stacks' => $stacks, 'samples' => $samples],
        ];
    }

    /**
     * @param Tree<Edge> $tree
     *
     * @return array<string, array> Nodes as `function:wt:ct`.
     */
    private static function shape(Tree $tree): array
    {
        $map = static function (array $branches) use (&$map): array {
            $result = [];
            /** @var Branch<Edge> $branch */
            foreach ($branches as $branch) {
                $cost = $branch->item->cost;
                $result["{$branch->item->callee}:{$cost->wt}:{$cost->ct}"] = $map($branch->children);
            }
            return $result;
        };

        return $map(\array_values($tree->root));
    }
}
