<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Stacks;

use Buggregator\Trap\Module\Profiler\Compaction\Nodes;
use Buggregator\Trap\Module\Profiler\Compaction\StackTree;
use Buggregator\Trap\Support\TimeSlice;

/**
 * A phpspy trace read as it comes, in pieces of any size: the samples complete in the text read so far are merged
 * into the call tree. See {@see ProfileBuilder} for the format.
 *
 * A function is told apart by its name and file from the start; its name in the profile takes the file only when
 * the name comes in several files, which is known when the profile is built, see {@see self::names()}.
 *
 * A read that passes a limit or meets a record that is not phpspy's throws, keeping the samples read before:
 * the trace takes no more text then. Past a limit of the profile, {@see ProfileFull}, the samples read before
 * make a whole profile, which ends at {@see self::settled()}.
 *
 * @internal
 */
final class PhpspyTrace
{
    /** Name phpspy gives file-scope code. */
    public const MAIN = '<main>';

    /** Bytes of a line not ended yet: a single-line sample of the deepest stack takes a few megabytes. */
    public const MAX_LINE = 16 * 1024 * 1024;

    /** Files phpspy gives frames that have none. */
    private const NO_FILE = ['' => true, '<internal>' => true, '<elided>' => true];

    /** Frames that may wait in the chunks of unfinished samples, as many as of this many deepest samples. */
    private const MAX_PENDING_DEEPEST = 10;

    /**
     * Samples after which the chunks of an unfinished one are dropped: its last chunk is lost. The chunks of the
     * samples of several processes come interleaved, but not that far apart.
     */
    private const LOST_AFTER_SAMPLES = 1000;

    public readonly Nodes $nodes;
    public readonly SamplingPeriod $sampling;

    /** @var list<array{string, string}> Functions and files by IDs */
    private array $functions = [];

    /** @var array<array-key, array<array-key, int<0, max>>> IDs by functions and files */
    private array $ids = [];

    /** Text after the last line break */
    private string $rest = '';

    /** @var int<0, max> */
    private int $lines = 0;

    /** Whether the trace is in single-line mode; null until a line with a frame tells */
    private ?bool $single = null;

    /** @var list<array{string, string}> Frames of the sample being read, from the leaf */
    private array $frames = [];

    /** @var array<string, array<int, list<array{string, string}>>> Chunks of unfinished samples by traces and indexes */
    private array $chunks = [];

    /**
     * @var array<string, int<0, max>> Samples read when the first chunk of an unfinished sample came, by traces;
     *      see {@see self::$samples}
     */
    private array $chunkedAt = [];

    /** Frames in {@see self::$chunks}, an empty chunk counting as one */
    private int $pending = 0;

    /** @var int<0, max> */
    private int $samples = 0;

    /** @var int<0, max> Frames of the samples */
    private int $framesRead = 0;

    /** @var int<0, max> */
    private int $records = 0;

    private bool $failed = false;

    /** `# trace_ts` of the sample being read */
    private ?float $timestamp = null;

    /** `# pid` of the sample being read */
    private string $pid = '';

    /** @var array<string, array{float|null, string}> Timestamps and pids of the chunked samples, by traces */
    private array $stamps = [];

    /** @var int<0, max> Bytes given to {@see self::read()} */
    private int $given = 0;

    /** @var int<0, max> See {@see self::settled()} */
    private int $settled = 0;

    /**
     * @param positive-int $maxNodes See {@see ProfileBuilder::__construct()}.
     * @param positive-int $maxFunctions
     * @param positive-int $maxDepth
     * @param positive-int $maxSamples
     * @param positive-int $maxFrames
     * @param positive-int $maxRecords
     * @param SamplingPeriod|null $sampling The period measured by the profiles of the trace before, see
     *        {@see SamplingPeriod}.
     */
    public function __construct(
        int $maxNodes,
        private readonly int $maxFunctions,
        private readonly int $maxDepth,
        private readonly int $maxSamples,
        private readonly int $maxFrames,
        private readonly int $maxRecords,
        private readonly ?TimeSlice $timeSlice = null,
        ?SamplingPeriod $sampling = null,
    ) {
        // Keyed by the most functions there may be, the nodes need not know how many come
        $this->nodes = new Nodes($maxNodes, $maxFunctions, timeSlice: $timeSlice);
        $this->sampling = $sampling ?? new SamplingPeriod();
    }

    /**
     * Whether the text starts as a phpspy trace: with a frame or a metadata record, as `# trace_ts = 1.5` of `-d t`
     * or the peeks and memory of `-e`, `-g` and `-m`.
     *
     * @return bool|null Null when the first record is not complete yet.
     */
    public static function starts(string $text): ?bool
    {
        $text = \ltrim($text, "\r\n");
        $end = \strcspn($text, "\t\n");
        if ($end === \strlen($text)) {
            return null;
        }

        $record = \rtrim(\substr($text, 0, $end), "\r");
        return \preg_match('/^# (?:[\w.]+ = |(?:varpeek|glopeek) \S|mem \d)/', $record) === 1
            || self::parseFrame($record) !== null;
    }

    /**
     * Reads the text that follows the text read before. A line is read when its line break comes.
     *
     * @throws ProfileFull When a limit of the profile is passed.
     * @throws \InvalidArgumentException When a record is neither a frame nor metadata, or another limit is passed.
     */
    public function read(string $text): void
    {
        $this->failed and throw new \LogicException('The trace takes no more text after a failed read.');

        $base = $this->given - \strlen($this->rest);
        $this->given += \strlen($text);
        // A piece of a long line: appended in place, not copied with the rest
        if (!\str_contains($text, "\n")) {
            $this->rest .= $text;
            if (\strlen($this->rest) > self::MAX_LINE) {
                $this->failed = true;
                throw new \InvalidArgumentException(\sprintf(
                    'Line %d is longer than %d bytes.',
                    $this->lines + 1,
                    self::MAX_LINE,
                ));
            }
            return;
        }
        // The rest has no line break: a long line is not searched again on every read
        $from = \strlen($this->rest);
        $text = $this->rest . $text;
        $this->rest = '';
        $offset = 0;
        try {
            while (($end = \strpos($text, "\n", \max($offset, $from))) !== false) {
                $this->line(++$this->lines, \rtrim(\substr($text, $offset, $end - $offset), "\r"));
                $offset = $end + 1;
                if ($this->frames === [] && $this->timestamp === null && $this->pid === '') {
                    $this->settled = \max(0, $base + $offset);
                }
            }
            \strlen($text) - $offset <= self::MAX_LINE or throw new \InvalidArgumentException(\sprintf(
                'Line %d is longer than %d bytes.',
                $this->lines + 1,
                self::MAX_LINE,
            ));
        } catch (\InvalidArgumentException $e) {
            $this->failed = true;
            throw $e;
        }
        $this->rest = \substr($text, $offset);
    }

    /**
     * Checks that the whole trace has samples, once it is read.
     *
     * @throws \InvalidArgumentException When it has none.
     */
    public function finish(): void
    {
        // The frames left have no end of their sample: it was cut off
        $this->samples > 0 or throw new \InvalidArgumentException(
            $this->frames === []
                ? 'The trace has no samples.'
                : 'The trace has no complete samples: a sample ends with a blank line, or a line break in single-line mode.',
        );
    }

    /**
     * @return int<0, max>
     */
    public function samples(): int
    {
        return $this->samples;
    }

    /**
     * Bytes given to {@see self::read()} up to the end of the last line after which no sample was open:
     * where a new trace may start reading the rest of the text. A chunked sample open there is left out: once
     * the text stops growing, its last chunk is lost, and waiting for it would read the samples after it again.
     *
     * @return int<0, max>
     */
    public function settled(): int
    {
        return $this->settled;
    }

    /**
     * @return float|null Seconds, see {@see SamplingPeriod::seconds()}.
     */
    public function period(): ?float
    {
        return $this->sampling->seconds();
    }

    /**
     * Names of the functions of the samples read so far. A name that comes in several real files takes the file,
     * as `{closure} (/app/routes.php)`; otherwise the frames of the name are one function, the ones of no file too.
     *
     * @return array{list<non-empty-string>, array<non-empty-string, true>, array<int, int<0, max>>|null}
     *         The names by function IDs, the names of file-scope code, and the IDs of the functions by the frames
     *         of {@see self::$nodes} when they differ from the frames; see {@see Nodes::relabel()}.
     */
    public function names(): array
    {
        $files = [];
        foreach ($this->functions as [$function, $file]) {
            $file === '' or $files[$function] = ($files[$function] ?? 0) + 1;
        }

        $names = [];
        $ids = [];
        $frames = [];
        $fileScope = [];
        foreach ($this->functions as $frame => [$function, $file]) {
            $name = $function === '' ? StackTree::UNKNOWN : $function;
            ($files[$function] ?? 0) > 1 && $file !== '' and $name .= " ($file)";
            if (!isset($ids[$name])) {
                $ids[$name] = \count($names);
                $names[] = $name;
            }
            $frames[$frame] = $ids[$name];
            $function === self::MAIN and $fileScope[$name] = true;
        }

        return [$names, $fileScope, \count($names) === \count($frames) ? null : $frames];
    }

    /**
     * @return array{string, string}|null The function and the file; null when the record is not a frame.
     */
    private static function parseFrame(string $record): ?array
    {
        // The function is the second word, as phpspy's flame graph tool takes it; the file may have spaces,
        // and so may the PHP 8.4 name of a closure, which has its file
        return \preg_match('/^\d+ (\S*?\{closure:.*?\}|\S*) (.*):-?\d+(?::\w+)?$/', $record, $match) === 1
            ? [$match[1], $match[2]]
            : null;
    }

    /**
     * A chunk with no frames takes memory too.
     */
    private static function weight(array $chunk): int
    {
        return \max(1, \count($chunk));
    }

    /**
     * phpspy ends a frame or a metadata record with the frame delimiter, and a sample with the trace delimiter:
     * a line break each by default, a tab and a line break in single-line mode (`-1`). The first line with a frame
     * tells the mode: a peeked value in a metadata record may end with a tab in the default mode too, and the
     * records of `-e` come before the frame they peek into, so a single line may start with metadata.
     */
    private function line(int $number, string $line): void
    {
        if ($line === '') {
            $this->record($number, null);
            return;
        }
        $this->single ??= match (true) {
            \str_ends_with($line, "\t") && \preg_match('/(?:^|\t)\d+ /', $line) === 1 => true,
            $line[0] !== '#' => false,
            default => null,
        };
        if ($this->single !== true) {
            $this->record($number, $line);
            return;
        }

        // Walked, not exploded: a line of millions of empty records would take gigabytes as an array
        for ($offset = 0, $length = \strlen($line); $offset < $length; $offset = $end + 1) {
            $end = \strpos($line, "\t", $offset);
            $end === false and $end = $length;
            $this->record($number, \substr($line, $offset, $end - $offset));
        }
        $this->record($number, null);
    }

    /**
     * @param string|null $record Null ends a sample.
     */
    private function record(int $number, ?string $record): void
    {
        $this->timeSlice?->tick();
        ++$this->records <= $this->maxRecords or throw new ProfileFull(
            "The profile has more than {$this->maxRecords} lines or records.",
        );
        if ($record === '') {
            return;
        }
        if ($record === null) {
            $this->stamp();
            $this->emit($this->frames);
            $this->frames = [];
            return;
        }

        if ($record[0] === '#') {
            $this->metadata($record);
            return;
        }

        $this->frames[] = self::parseFrame($record) ?? throw new \InvalidArgumentException(\sprintf(
            'Line %d is not a phpspy frame `<depth> <function> <file>:<line>`: `%s`.',
            $number,
            \mb_strimwidth($record, 0, 80, '...'),
        ));
        \count($this->frames) <= $this->maxDepth or throw $this->tooDeep();
    }

    private function metadata(string $record): void
    {
        if (\preg_match('/^# (trace_ts|pid) = (\d+(?:\.\d+)?)$/', $record, $match) === 1) {
            $match[1] === 'pid' ? $this->pid = $match[2] : $this->timestamp = (float) $match[2];
            return;
        }
        if (\preg_match('/^# trace_id = (\d+)\.(\d+)([~!])$/', $record, $match) !== 1) {
            return;
        }

        // The chunks of a sample may have the samples of other processes between them
        [, $trace, $index] = $match;
        // A chunk may end between the timestamp and the pid: they are of the sample, kept until its last chunk
        [$timestamp, $pid] = $this->stamps[$trace] ?? [null, ''];
        $this->stamps[$trace] = [$this->timestamp ?? $timestamp, $this->pid === '' ? $pid : $this->pid];
        [$this->timestamp, $this->pid] = [null, ''];
        $index = (int) $index;
        $this->pending += self::weight($this->frames)
            - (isset($this->chunks[$trace][$index]) ? self::weight($this->chunks[$trace][$index]) : 0);
        $this->chunks[$trace][$index] = $this->frames;
        $this->chunkedAt[$trace] ??= $this->samples;
        $this->frames = [];
        $maxPending = self::MAX_PENDING_DEEPEST * $this->maxDepth;
        $this->pending <= $maxPending or throw new \InvalidArgumentException(
            "More than $maxPending frames wait in the chunks of unfinished samples.",
        );
        if ($match[3] === '!') {
            [$this->timestamp, $this->pid] = $this->stamps[$trace];
            unset($this->stamps[$trace]);
            $this->stamp();
            $parts = $this->chunks[$trace];
            unset($this->chunks[$trace], $this->chunkedAt[$trace]);
            $this->pending -= \array_sum(\array_map(self::weight(...), $parts));
            \ksort($parts);
            // A lost chunk drops the sample, as phpspy's own `stackcollapse-phpspy.pl` does
            \count($parts) === $index + 1 && \array_key_last($parts) === $index
                and $this->emit(\array_merge(...$parts));
        }
    }

    /**
     * Drops the chunks of the samples unfinished for {@see self::LOST_AFTER_SAMPLES} samples: a trace read for hours
     * would gather them up to the limit of {@see self::MAX_PENDING_DEEPEST}.
     */
    private function dropLost(): void
    {
        foreach ($this->chunkedAt as $trace => $at) {
            // A trace ID of digits is an integer key
            $trace = (string) $trace;
            if ($this->samples - $at <= self::LOST_AFTER_SAMPLES) {
                // In the order they came: the rest came later
                return;
            }
            $this->pending -= \array_sum(\array_map(self::weight(...), $this->chunks[$trace] ?? []));
            unset($this->chunks[$trace], $this->stamps[$trace], $this->chunkedAt[$trace]);
        }
    }

    /**
     * Gives the timestamp of the sample that ends to {@see self::$sampling}.
     */
    private function stamp(): void
    {
        $this->timestamp === null or $this->sampling->add($this->timestamp, $this->pid);
        $this->timestamp = null;
        $this->pid = '';
    }

    /**
     * Adds a sample to the tree, or throws over a limit before it changes anything.
     *
     * @param list<array{string, string}> $frames From the leaf.
     */
    private function emit(array $frames): void
    {
        if ($frames === []) {
            return;
        }
        $depth = \count($frames);
        $depth <= $this->maxDepth or throw $this->tooDeep();
        $this->samples < $this->maxSamples or throw new ProfileFull(
            "The trace has more than {$this->maxSamples} samples.",
        );
        $this->framesRead + $depth <= $this->maxFrames or throw new ProfileFull(
            "The samples have more than {$this->maxFrames} frames.",
        );

        $new = [];
        foreach ($frames as $i => [$function, $file]) {
            isset(self::NO_FILE[$file]) and $frames[$i][1] = $file = '';
            isset($this->ids[$function][$file]) or $new["$function\0$file"] = true;
        }
        \count($this->functions) + \count($new) <= $this->maxFunctions or throw new ProfileFull(
            "The profile has more than {$this->maxFunctions} functions.",
        );

        $path = [];
        for ($i = $depth - 1; $i >= 0; --$i) {
            [$function, $file] = $frames[$i];
            $id = $this->ids[$function][$file] ?? null;
            if ($id === null) {
                $id = $this->ids[$function][$file] = \count($this->functions);
                $this->functions[] = [$function, $file];
            }
            $path[] = $id;
        }

        ++$this->samples;
        $this->framesRead += $depth;
        // A sample weighs 1 until the profile gives it the period
        $this->nodes->sample($path, 1.0, 1);
        $this->chunkedAt === [] or $this->dropLost();
        $this->timeSlice?->tick();
    }

    private function tooDeep(): \InvalidArgumentException
    {
        return new \InvalidArgumentException("A sample has more than {$this->maxDepth} frames.");
    }
}
