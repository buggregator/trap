<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Stacks;

use Buggregator\Trap\Module\Profiler\Compaction\NodeBudget;
use Buggregator\Trap\Module\Profiler\Compaction\Nodes;
use Buggregator\Trap\Module\Profiler\Compaction\Report;
use Buggregator\Trap\Module\Profiler\Compaction\StackTree;
use Buggregator\Trap\Module\Profiler\Gzip;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Support\TimeSlice;

/**
 * Builds a profile from stack samples written as text: phpspy traces, which reli-prof writes too, and collapsed
 * (folded) stacks.
 *
 * phpspy writes a sample as its frames from the leaf, `<depth> <function> <file>:<line>` each, and the end
 * of the sample, see {@see PhpspyTrace}. Records starting with `#` are metadata, and
 * `# trace_id = <trace>.<chunk>~` ends a chunk of a sample longer than the output buffer (`-b`): `!` in place of `~`
 * ends its last chunk. reli-prof's `phpspy_with_opcode` template adds the opcode after the line.
 *
 * A collapsed line is a stack from the root and its count: `main;foo;bar 3`.
 *
 * The samples with the same stack path are merged into a node, as in a sampled speedscope profile: `ct` counts
 * the samples a function is on the stack in. With the sampling period known, the wall time is the samples
 * times the period. Frames are told apart by name; phpspy frames of the same name in different files, as the
 * closures or the file-scope code of included files, by the file too: `{closure} (/app/routes.php)`.
 *
 * @psalm-import-type Metadata from Profile
 *
 * @internal
 */
final class ProfileBuilder
{
    /** Size limit of a body in bytes, compressed or not. */
    public const MAX_SIZE = 8 * 1024 * 1024;

    /** Size limit of the decompressed text in bytes: phpspy repeats every frame of every sample. */
    public const MAX_INFLATED_SIZE = 32 * 1024 * 1024;

    /** Limit of the frames of a sample. */
    public const MAX_DEPTH = 10_000;

    /**
     * Limit of the functions, told apart by their files too. A function takes about 2 KB in a kept profile and
     * more during the build, as a node does: within the memory left, a build gets half as many functions as nodes,
     * see {@see NodeBudget}.
     */
    public const MAX_FUNCTIONS = 50_000;

    /** Limit of the samples of a phpspy trace, to bound the time a build takes on shallow samples. */
    public const MAX_SAMPLES = 500_000;

    /** Limit of the frames of all the samples, to bound the time a build holds the build lock. */
    public const MAX_FRAMES = 2_000_000;

    /**
     * Limit of the lines, or the records of a single-line trace: blank ones and metadata take time to read too.
     * Twice the frames leave room for an end and a few metadata records per sample.
     */
    public const MAX_RECORDS = 2 * self::MAX_FRAMES;

    /** Limit of the summed counts: floats hold integers exactly up to 2^53. */
    private const MAX_VALUE = 2 ** 53;

    /**
     * @param positive-int $maxSize Limit of the body size in bytes.
     * @param positive-int $maxInflatedSize Limit of the decompressed size in bytes.
     * @param positive-int|null $maxNodes Limit of the tree nodes, over which the tree is compacted;
     *        by default, what the memory left affords when the build starts, see {@see NodeBudget}.
     * @param positive-int $maxDepth Limit of the frames of a sample.
     * @param positive-int|null $maxFunctions Limit of the functions; by default, what the memory left affords
     *        when the build starts, up to {@see self::MAX_FUNCTIONS}.
     * @param positive-int $maxSamples Limit of the samples of a phpspy trace.
     * @param positive-int $maxFrames Limit of the frames of all the samples.
     * @param positive-int $maxRecords Limit of the lines, or the records of a single-line trace.
     */
    public function __construct(
        public readonly int $maxSize = self::MAX_SIZE,
        public readonly int $maxInflatedSize = self::MAX_INFLATED_SIZE,
        public readonly ?int $maxNodes = null,
        public readonly int $maxDepth = self::MAX_DEPTH,
        public readonly ?int $maxFunctions = null,
        public readonly int $maxSamples = self::MAX_SAMPLES,
        public readonly int $maxFrames = self::MAX_FRAMES,
        public readonly int $maxRecords = self::MAX_RECORDS,
    ) {}

    /**
     * @param string $content Text, gzip-compressed or not.
     *
     * @throws \InvalidArgumentException When the content is too large or is not valid gzip.
     */
    public function decode(string $content): string
    {
        \strlen($content) > $this->maxSize
            and throw new \InvalidArgumentException("The profile is larger than {$this->maxSize} bytes.");

        return Gzip::isCompressed($content) ? Gzip::inflate($content, $this->maxInflatedSize) : $content;
    }

    /**
     * @param Metadata $metadata Gets `profile_type`, and `clock` and `period` with the period;
     *        `compacted` when the tree was over the node limit, as {@see Report::toArray()} tells, with the `limit`.
     * @param array<non-empty-string, non-empty-string> $tags
     * @param non-empty-string|null $name Profile name, goes to the `name` tag.
     * @param float|null $period Sampling period in seconds; by default, the one the timestamps of the samples
     *        measure, see {@see PhpspyTrace::period()}.
     *
     * @throws \InvalidArgumentException When the text is not a phpspy trace or has no samples.
     */
    public function phpspy(
        string $content,
        \DateTimeInterface $date = new \DateTimeImmutable(),
        array $metadata = [],
        array $tags = [],
        ?string $name = null,
        ?float $period = null,
        ?TimeSlice $timeSlice = null,
    ): Profile {
        $trace = $this->phpspyTrace($timeSlice);
        $trace->read($content);
        $trace->finish();

        return $this->phpspyProfile($trace, $trace->nodes, $date, $metadata, $tags, $name, $period, $timeSlice);
    }

    /**
     * A phpspy trace to read as it comes, with the limits of this builder.
     *
     * @param positive-int $share Traces read at once, this one too, that share the memory left.
     * @param bool $live Whether the trace is read as it grows, beside the server: its memory is measured as it is,
     *        as a collection of the cycles would stall the server.
     * @param SamplingPeriod|null $sampling The period measured by the profiles of the trace before.
     */
    public function phpspyTrace(
        ?TimeSlice $timeSlice = null,
        int $share = 1,
        bool $live = false,
        ?SamplingPeriod $sampling = null,
    ): PhpspyTrace {
        // The functions too: their tables grow beside the nodes
        $nodes = NodeBudget::nodes(usage: $live ? \max(0, \memory_get_usage()) : null, share: $share);

        return new PhpspyTrace(
            $this->maxNodes ?? $nodes,
            $this->maxFunctions ?? self::functionsOf($nodes),
            $this->maxDepth,
            $this->maxSamples,
            $this->maxFrames,
            $this->maxRecords,
            $timeSlice,
            $sampling,
        );
    }

    /**
     * The profile of the samples of the trace read so far, which may be read on after.
     *
     * The node limit is what the memory left affords now, as the trace and the profiles built before take memory
     * meanwhile; at most the limit of the trace.
     *
     * @param Metadata $metadata See {@see self::phpspy()}.
     * @param float|null $period See {@see self::phpspy()}.
     *
     * @throws \InvalidArgumentException When there are no samples, or the period is too long for them.
     */
    public function phpspySnapshot(
        PhpspyTrace $trace,
        \DateTimeInterface $date,
        array $metadata = [],
        ?float $period = null,
        ?TimeSlice $timeSlice = null,
    ): Profile {
        // The usage as it is: a live trace is built every few seconds, and a collection of the cycles stalls the server
        $nodes = $trace->nodes->copy(
            $this->maxNodes ?? \min($trace->nodes->maxNodes, NodeBudget::nodes(usage: \max(0, \memory_get_usage()))),
        );

        return $this->phpspyProfile($trace, $nodes, $date, $metadata, [], null, $period, $timeSlice);
    }

    /**
     * @param Metadata $metadata See {@see self::phpspy()}; `clock` is `cpu` on the CPU clock.
     * @param array<non-empty-string, non-empty-string> $tags
     * @param non-empty-string|null $name Profile name, goes to the `name` tag.
     * @param float|null $period Sampling period in seconds.
     * @param bool $cpuClock The samples measure CPU time: with the period, it goes to `cpu` and to `wt`.
     *
     * @throws \InvalidArgumentException When a line is not a stack and a count, or there are no samples.
     */
    public function collapsed(
        string $content,
        \DateTimeInterface $date = new \DateTimeImmutable(),
        array $metadata = [],
        array $tags = [],
        ?string $name = null,
        ?float $period = null,
        bool $cpuClock = false,
        ?TimeSlice $timeSlice = null,
    ): Profile {
        $functions = new Functions();
        $limit = $this->functionLimit();
        $this->stacks($content, static function (array $stack) use ($functions, $limit): void {
            foreach ($stack as $function) {
                $functions->id($function);
            }
            $functions->count() <= $limit
                or throw new \InvalidArgumentException("The profile has more than $limit functions.");
        }, $timeSlice);

        $nodes = new Nodes($this->maxNodes ?? NodeBudget::nodes(), $functions->count(), timeSlice: $timeSlice);
        $samplePeriod = self::microseconds($period);
        $this->stacks($content, static function (array $stack, int $count) use ($functions, $nodes, $samplePeriod): void {
            $path = [];
            foreach ($stack as $function) {
                $path[] = $functions->id($function);
            }
            $nodes->sample($path, (float) $count * $samplePeriod, $count);
            $nodes->timeSlice?->tick();
        }, $timeSlice);

        $fileScope = [PhpspyTrace::MAIN => true];
        // Excimer names file-scope code by the path of its file, which a function name can't be
        foreach ($functions->names as $function) {
            \str_ends_with($function, '.php') and $fileScope[$function] = true;
        }
        return $this->profile($nodes, $functions->names, $fileScope, $date, $metadata, $tags, $name, $period, $cpuClock, $timeSlice);
    }

    /**
     * @return \Generator<positive-int, string> Lines without the line break, by their numbers.
     */
    private static function lines(string $content): \Generator
    {
        $number = 0;
        $offset = 0;
        $length = \strlen($content);
        while ($offset < $length) {
            $end = \strpos($content, "\n", $offset);
            $end === false and $end = $length;
            yield ++$number => \rtrim(\substr($content, $offset, $end - $offset), "\r");
            $offset = $end + 1;
        }
    }

    private static function microseconds(?float $period): float
    {
        $period === null || ($period > 0.0 && \is_finite($period))
            or throw new \InvalidArgumentException('The sampling period must be a positive number of seconds.');

        return $period === null ? 0.0 : $period * 1e6;
    }

    /**
     * @return positive-int
     */
    private static function functionsOf(int $nodes): int
    {
        return \max(1, \min(self::MAX_FUNCTIONS, \intdiv($nodes, 2)));
    }

    /**
     * @param \Closure(non-empty-list<non-empty-string>, positive-int): void $onStack Gets the functions
     *        of the stack from the root, and its count.
     *
     * @throws \InvalidArgumentException When a line is not a stack and a count, or there are no samples.
     */
    private function stacks(string $content, \Closure $onStack, ?TimeSlice $timeSlice): void
    {
        $total = 0;
        $read = 0;
        foreach (self::lines($content) as $number => $line) {
            $number <= $this->maxRecords or throw new \InvalidArgumentException(
                "The profile has more than {$this->maxRecords} lines or records.",
            );
            if (\trim($line) === '') {
                continue;
            }
            \preg_match('/^(.*\S)\s+(\d+)$/', $line, $match) === 1 or throw new \InvalidArgumentException(
                \sprintf(
                    'Line %d is not a collapsed stack `frame;frame;frame count`: `%s`.',
                    $number,
                    \mb_strimwidth($line, 0, 80, '...'),
                ),
            );
            $count = (int) $match[2];
            if ($count <= 0) {
                continue;
            }
            $depth = \substr_count($match[1], ';') + 1;
            $depth <= $this->maxDepth or throw new \InvalidArgumentException(
                "Line $number has more than {$this->maxDepth} frames.",
            );
            $read += $depth;
            $read <= $this->maxFrames or throw new \InvalidArgumentException(
                "The stacks have more than {$this->maxFrames} frames.",
            );
            $total += $count;
            $total <= self::MAX_VALUE or throw new \InvalidArgumentException('The counts are too large.');
            $onStack(
                \array_map(
                    static fn(string $frame): string => $frame === '' ? StackTree::UNKNOWN : $frame,
                    \explode(';', $match[1]),
                ),
                $count,
            );
            $timeSlice?->tick();
        }

        $total > 0 or throw new \InvalidArgumentException('The profile has no samples.');
    }

    /**
     * @return positive-int
     */
    private function functionLimit(): int
    {
        return $this->maxFunctions ?? self::functionsOf(NodeBudget::nodes());
    }

    /**
     * @param Nodes $nodes The nodes of the trace, or a copy of them: the build changes them.
     * @param Metadata $metadata
     * @param array<non-empty-string, non-empty-string> $tags
     * @param non-empty-string|null $name
     */
    private function phpspyProfile(
        PhpspyTrace $trace,
        Nodes $nodes,
        \DateTimeInterface $date,
        array $metadata,
        array $tags,
        ?string $name,
        ?float $period,
        ?TimeSlice $timeSlice,
    ): Profile {
        $period ??= $trace->period();
        $samplePeriod = self::microseconds($period);
        // A sample weighs 1 in the trace, as the period may be measured later
        if ($period !== null) {
            foreach ($nodes->tree->value as $node => $value) {
                $timeSlice?->tick();
                $nodes->tree->value[$node] = $value * $samplePeriod;
            }
        }

        [$names, $fileScope, $frames] = $trace->names();
        $frames === null or $nodes->relabel($frames);
        return $this->profile($nodes, $names, $fileScope, $date, $metadata, $tags, $name, $period, false, $timeSlice);
    }

    /**
     * @param list<non-empty-string> $names Function names by frames.
     * @param array<non-empty-string, true> $fileScope
     * @param Metadata $metadata
     * @param array<non-empty-string, non-empty-string> $tags
     * @param non-empty-string|null $name
     */
    private function profile(
        Nodes $nodes,
        array $names,
        array $fileScope,
        \DateTimeInterface $date,
        array $metadata,
        array $tags,
        ?string $name,
        ?float $period,
        bool $cpuClock,
        ?TimeSlice $timeSlice,
    ): Profile {
        $metadata['profile_type'] = 'sampled';
        if ($period !== null) {
            $metadata['clock'] = $cpuClock ? 'cpu' : 'wall';
            $metadata['period'] = $period;
        }
        $name === null or $tags += ['name' => $name];
        // Node 0 sums the samples: a period too long for them would overflow the integer costs
        $nodes->tree->value[0] <= self::MAX_VALUE
            or throw new \InvalidArgumentException('The wall time is too large: the `period` is too long.');

        $nodes->compact();
        [$root, $rootName] = StackTree::root($nodes, $names, $fileScope)
            ?? throw new \InvalidArgumentException('The profile has no samples.');
        if (!$nodes->report->isEmpty()) {
            $nodes->report->measure($nodes->tree);
            $metadata['compacted'] = $nodes->report->toArray() + ['limit' => $nodes->maxNodes];
        }

        $metrics = match (true) {
            $period === null => [],
            $cpuClock => ['wt' => 'value', 'cpu' => 'value'],
            default => ['wt' => 'value'],
        };
        $tree = StackTree::build($nodes, $root, $rootName, $names, $metrics);
        unset($nodes);

        /** @var Metadata $metadata */
        return Profile::fromTree($tree, $date, $metadata, $tags, $timeSlice);
    }
}
