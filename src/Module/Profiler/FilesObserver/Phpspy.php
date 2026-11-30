<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\FilesObserver;

use Buggregator\Trap\Module\Profiler\BuildLock;
use Buggregator\Trap\Module\Profiler\BuildQueueFull;
use Buggregator\Trap\Module\Profiler\Compaction\Report;
use Buggregator\Trap\Module\Profiler\Config\Phpspy as Config;
use Buggregator\Trap\Module\Profiler\Frame as ProfilerFrame;
use Buggregator\Trap\Module\Profiler\InterimFrame;
use Buggregator\Trap\Module\Profiler\Stacks\PhpspyTrace;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileFull;
use Buggregator\Trap\Module\Profiler\Stacks\SamplingPeriod;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Server\Event\EventConsumers;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Server\Service\FilesObserver\FileInfo;
use Buggregator\Trap\Server\Service\FilesObserver\FollowsFiles;
use Buggregator\Trap\Server\Service\FilesObserver\ForgetsFiles;
use Buggregator\Trap\Server\Service\FilesObserver\FrameConverter;
use Buggregator\Trap\Support\TimeSlice;

/**
 * Follows phpspy and reli-prof traces as they grow: a profile per trace, updated in place.
 *
 * Each check reads the bytes added since the last one and takes the samples completed in them; the profile
 * of what is read is built again every {@see Config::$updateInterval} seconds at least, or four times as long
 * as the last build took, and goes to the event consumers only, as an {@see InterimFrame} with a replace key,
 * which the web UI shows as live. A trace that grows no more for {@see Config::$idleAfter} seconds ends its
 * profile, which all the senders get then.
 *
 * A trace that grows after its end starts a new profile where the last one ended, and so does a profile past
 * a limit of samples, frames, lines or functions. A trace written anew at its path, or truncated, starts a new
 * profile from its start. At text that is not phpspy's, or past another limit, the trace is no longer read:
 * its profile ends with the samples read before, and it is not read again until it is written anew.
 *
 * A file is a trace when its first record is a phpspy frame or metadata. At most {@see self::MAX_TRACES} traces
 * are followed at once, each with the nodes of its share of the memory left when it starts.
 *
 * @internal
 */
final class Phpspy implements FrameConverter, ForgetsFiles, FollowsFiles
{
    /** Bytes read per check at most, so that a check never takes long: a large trace is read over several. */
    public const MAX_READ = 4 * 1024 * 1024;

    /** Traces followed at once at most: the others wait, as each keeps its call tree between the builds. */
    public const MAX_TRACES = 8;

    private const CHUNK = 64 * 1024;

    /** Seconds between the updates of a profile at most, however long its build takes */
    private const MAX_UPDATE_INTERVAL = 60.0;

    /** Bytes read to tell a trace by its first record */
    private const HEAD_SIZE = 4096;

    /** Paths kept in each of the maps of files told about, at most: the oldest go first */
    private const MAX_PATHS = 10_000;

    /** @var array<string, PhpspyFile> Traces being followed */
    private array $files = [];

    /** @var array<string, EndedTrace> Traces whose profile ended, while their files stay */
    private array $ended = [];

    /**
     * @var array<string, array{trace: bool, size: int<0, max>, mtime: int<0, max>, at: float}> Whether files are
     *      traces, as their first records tell, and their sizes and mtimes when they were told so
     */
    private array $verdicts = [];

    /** @var array<string, true> Files warned about as unreadable, until they are read */
    private array $unreadable = [];

    /** @var array<string, true> Traces warned about as waiting for others to end, see {@see self::MAX_TRACES} */
    private array $waiting = [];

    private readonly ?float $period;

    /** Whether the profile is built as the trace grows: only the event consumers get it then */
    private readonly bool $live;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock Seconds; {@see \microtime()} by default, for tests.
     * @param EventConsumers|null $consumers Without them, the profile is built only at the end; with them by default.
     */
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly ProfileBuilder $profileBuilder,
        private readonly BuildLock $lock,
        ?\Closure $clock = null,
        ?EventConsumers $consumers = null,
    ) {
        $this->live = $consumers?->active ?? true;
        $period = $config->period;
        if ($period !== null && !($period > 0.0 && \is_finite($period))) {
            $logger->warning('phpspy: TRAP_PHPSPY_PERIOD is not a positive number of seconds, ignored.');
            $period = null;
        }
        $this->period = $period;
        $this->clock = $clock ?? static fn(): float => \microtime(true);
    }

    /**
     * Reads the head of a file once, again only when the file gets smaller: written anew. A file that is not
     * a trace is read again when it changes, as a trace may take its place.
     */
    #[\Override]
    public function validate(FileInfo $file): bool
    {
        $verdict = $this->verdicts[$file->path] ?? null;
        if ($verdict !== null && $file->size >= $verdict['size'] && ($verdict['trace'] || (
            // Told a second after the mtime at least: a file may change unseen within the second of its mtime,
            // and an mtime ahead of the clock, as of a mount of another machine, tells nothing
            $file->size === $verdict['size'] && $file->mtime === $verdict['mtime']
            && $verdict['at'] - (float) $file->mtime >= 1.0
        ))) {
            return $verdict['trace'];
        }

        $head = @\file_get_contents($file->path, length: self::HEAD_SIZE);
        if ($head === false) {
            // A file removed since it was listed is not unreadable
            \is_file($file->path) and $this->unreadable($file->path);
            return false;
        }
        unset($this->unreadable[$file->path]);

        $isTrace = self::isTrace($head);
        // Not known until the first record is written
        $isTrace === null or $this->verdict($file, $isTrace);

        return $isTrace === true;
    }

    /**
     * @return \Traversable<int, ProfilerFrame>
     */
    #[\Override]
    public function follow(FileInfo $file): \Traversable
    {
        $handle = @\fopen($file->path, 'rb');
        if ($handle === false) {
            // A trace that can't be read ends its profile as it grows no more, see isReady(); one that waits too
            unset($this->waiting[$file->path]);
            \is_file($file->path) and $this->unreadable($file->path);
            return;
        }
        unset($this->unreadable[$file->path]);

        /** @var list<PhpspyFile> $ended */
        $ended = [];
        $state = $this->files[$file->path] ?? null;
        try {
            if ($state !== null && !$state->anchor->continues($handle, $state->offset, $file->path)) {
                // Written anew: the profile ends, and the new trace is read from its start
                [$ended[], $state] = [$state, null];
                unset($this->files[$file->path]);
            }
            $state ??= $this->start($file, $handle);
            if ($state !== null && !$state->stopped && $this->read($state, $handle, $file)) {
                // Past a limit of the profile: the next one goes on where it ends
                $ended[] = $state;
                unset($this->files[$file->path]);
                $state = $this->follower($file, $state->anchor, $state->trace->sampling);
            }
        } finally {
            \fclose($handle);
        }

        foreach ($ended as $trace) {
            yield from $this->end($trace, $file);
        }
        $state === null or yield from $this->update($state, $file);
    }

    /**
     * A trace is complete when it grows no more for {@see Config::$idleAfter} seconds, as when it can't be read,
     * or when it stopped. A trace waiting for others to end is not, to be read when it can.
     */
    #[\Override]
    public function isReady(FileInfo $file): bool
    {
        if (isset($this->waiting[$file->path])) {
            return false;
        }

        $state = $this->files[$file->path] ?? null;
        if ($state !== null) {
            return $state->stopped || ($this->clock)() - $state->grownAt >= $this->config->idleAfter;
        }

        // An mtime far ahead, of a mount with the clock of another machine, would keep the file pending
        $age = ($this->clock)() - (float) $file->mtime;
        return \abs($age) >= $this->config->idleAfter;
    }

    /**
     * Ends the profile of the trace.
     *
     * @return \Traversable<int, ProfilerFrame>
     */
    #[\Override]
    public function convert(FileInfo $file): \Traversable
    {
        $state = $this->files[$file->path] ?? null;
        $state === null or yield from $this->end($state, $file);
    }

    /**
     * Keeps where the trace ended while the file is there, see {@see self::start()}.
     */
    #[\Override]
    public function forget(string $path): void
    {
        $state = $this->files[$path] ?? null;
        unset($this->files[$path], $this->waiting[$path]);
        if (!\is_file($path)) {
            unset($this->ended[$path], $this->verdicts[$path], $this->unreadable[$path]);
            return;
        }

        $state === null or self::keep(
            $this->ended,
            $path,
            new EndedTrace($state->anchor, $state->stopped, $state->trace->sampling),
        );
    }

    /**
     * @return bool|null Null while the first record of a head shorter than {@see self::HEAD_SIZE} is not complete.
     */
    private static function isTrace(string $head): ?bool
    {
        return PhpspyTrace::starts($head) ?? (\strlen($head) < self::HEAD_SIZE ? null : false);
    }

    /**
     * Puts the value last in the map, and drops the oldest past {@see self::MAX_PATHS}: the paths of files removed
     * while they were not listed are never forgotten otherwise.
     *
     * @template T
     *
     * @param array<string, T> $map
     * @param T $value
     */
    private static function keep(array &$map, string $path, mixed $value): void
    {
        unset($map[$path]);
        \count($map) < self::MAX_PATHS or \array_shift($map);
        $map[$path] = $value;
    }

    /**
     * Starts to follow a trace: from its start, or from where its last profile ended when it goes on.
     *
     * @param resource $handle
     *
     * @return PhpspyFile|null Null for a trace that stopped and goes on, for a file that is not a trace (yet),
     *         and for a trace that waits for others to end.
     */
    private function start(FileInfo $file, $handle): ?PhpspyFile
    {
        $ended = $this->ended[$file->path] ?? null;
        $goesOn = $ended !== null && $ended->anchor->continues($handle, path: $file->path) ? $ended : null;
        if ($goesOn?->stopped) {
            unset($this->waiting[$file->path]);
            return null;
        }

        if ($goesOn === null) {
            // The verdict of a trace is kept while the file grows: a file of other text may have taken its place
            $head = \fseek($handle, 0) === 0 ? (string) \fread($handle, self::HEAD_SIZE) : '';
            $isTrace = self::isTrace($head);
            if ($isTrace !== true) {
                // No longer a trace to wait for: it ends as it grows no more
                unset($this->waiting[$file->path]);
                $isTrace === false and $this->verdict($file, false);
                return null;
            }
        }

        if (\count($this->files) >= self::MAX_TRACES) {
            isset($this->waiting[$file->path]) or $this->logger->warning(
                'phpspy: %s waits: %d traces are followed already, it is read when one of them ends.',
                \basename($file->path),
                self::MAX_TRACES,
            );
            $this->waiting[$file->path] = true;
            return null;
        }
        unset($this->ended[$file->path], $this->waiting[$file->path]);

        return $this->follower($file, $goesOn?->anchor ?? TraceAnchor::take($handle, 0), $goesOn?->sampling);
    }

    /**
     * A trace to follow from the anchor. It takes its share of the nodes the memory left affords, as if all the
     * traces that may be followed were: the trees of the traces stay between the builds, and the traces that start
     * together would take most of the memory each.
     */
    private function follower(FileInfo $file, TraceAnchor $from, ?SamplingPeriod $sampling): PhpspyFile
    {
        return $this->files[$file->path] = new PhpspyFile(
            $this->profileBuilder->phpspyTrace(new TimeSlice(), self::MAX_TRACES, live: true, sampling: $sampling),
            $from,
            $this->config->updateInterval,
            ($this->clock)(),
        );
    }

    /**
     * @param resource $handle
     *
     * @return bool Whether the profile passed a limit, see {@see ProfileFull}: it ends at {@see PhpspyFile::$anchor}.
     */
    private function read(PhpspyFile $state, $handle, FileInfo $file): bool
    {
        $read = $state->offset;
        $full = false;
        \fseek($handle, $state->offset);
        $limit = $state->offset + self::MAX_READ;
        while ($state->offset < $limit
            && ($chunk = \fread($handle, \min(self::CHUNK, $limit - $state->offset))) !== false && $chunk !== ''
        ) {
            $state->offset += \strlen($chunk);
            $state->grownAt = ($this->clock)();
            try {
                $state->trace->read($chunk);
            } catch (ProfileFull $e) {
                // A profile of no samples would start again where it is, and fill up again
                $state->trace->samples() > 0 ? $full = true : $this->stop($state, $file, $e);
                break;
            } catch (\InvalidArgumentException $e) {
                $this->stop($state, $file, $e);
                break;
            }
        }

        if ($state->offset !== $read) {
            $state->anchor = TraceAnchor::take(
                $handle,
                $state->stopped ? $state->offset : $state->start + $state->trace->settled(),
                $state->offset,
            );
        }

        return $full;
    }

    /**
     * @return \Traversable<int, ProfilerFrame>
     */
    private function update(PhpspyFile $state, FileInfo $file): \Traversable
    {
        if (!$this->live || $state->stopped || $state->trace->samples() === $state->built
            || ($this->clock)() - $state->builtAt < $state->interval
        ) {
            return;
        }

        try {
            $profile = $this->build($state, $file);
        } catch (BuildQueueFull) {
            // Built on a later check
            return;
        }
        // The key shows the profile as live in the web UI; the last frame, with none, ends that
        $profile === null or yield (new InterimFrame(
            ProfilerFrame\Payload::new(ProfilerFrame\Type::Phpspy, static fn(): Profile => $profile),
            \DateTimeImmutable::createFromInterface($profile->date),
        ))->withReplaceKey($state->uuid);
    }

    /**
     * @return \Traversable<int, ProfilerFrame> The last frame of the profile, for all the senders.
     */
    private function end(PhpspyFile $state, FileInfo $file): \Traversable
    {
        $profile = $state->profile;
        while ($state->trace->samples() > $state->built) {
            try {
                $profile = $this->build($state, $file) ?? $profile;
                break;
            } catch (BuildQueueFull) {
                // Waits for the build of another profile, in the observer's fiber
                \Fiber::suspend();
            }
        }
        if ($profile === null) {
            return;
        }

        /** @var mixed $compacted */
        $compacted = $profile->metadata['compacted'] ?? null;
        \is_array($compacted) and $this->logger->warning(
            'phpspy: %s is compacted to %d call tree nodes: %s.',
            \basename($file->path),
            (int) ($compacted['limit'] ?? 0),
            Report::summarize($compacted),
        );

        yield new ProfilerFrame(
            ProfilerFrame\Payload::new(ProfilerFrame\Type::Phpspy, static fn(): Profile => $profile),
            \DateTimeImmutable::createFromInterface($profile->date),
        );
    }

    /**
     * @return Profile|null Null when the profile can't be built: then the trace stops.
     *
     * @throws BuildQueueFull
     */
    private function build(PhpspyFile $state, FileInfo $file): ?Profile
    {
        $startedAt = 0.0;
        $samples = $state->trace->samples();
        // Of the profile: a trace that goes on after its last profile starts the next one past it
        $metadata = ['filename' => \basename($file->path), 'filesize' => \max(0, $state->anchor->offset - $state->start)];
        $host = \gethostname();
        \is_string($host) && $host !== '' and $metadata['hostname'] = $host;
        try {
            // Timed from when the lock is taken: a long build of another profile makes this one wait, not slow
            $profile = $this->lock->run(function () use ($state, $metadata, &$startedAt): Profile {
                $startedAt = ($this->clock)();
                return $this->profileBuilder->phpspySnapshot(
                    $state->trace,
                    // The event and the profile take the time of their latest state
                    new \DateTimeImmutable('@' . \sprintf('%.6F', $startedAt)),
                    $metadata,
                    period: $this->period,
                    timeSlice: new TimeSlice(),
                );
            });
        } catch (BuildQueueFull $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Any failure stops this trace only: the frames are built here, not where the observer catches
            $this->stop($state, $file, $e);
            // Not built again at the end: the profile built before ends it
            $state->built = $samples;
            return null;
        }

        $profile->uuid = $state->uuid;
        $state->profile = $profile;
        $state->built = $samples;
        $state->builtAt = ($this->clock)();
        // The time takes the suspensions of the build too, when the server is busy: an update is not put off for long
        $state->interval = \max(
            $this->config->updateInterval,
            \min(4.0 * ($state->builtAt - $startedAt), self::MAX_UPDATE_INTERVAL),
        );

        return $profile;
    }

    private function verdict(FileInfo $file, bool $isTrace): void
    {
        self::keep($this->verdicts, $file->path, [
            'trace' => $isTrace,
            'size' => $file->size,
            'mtime' => $file->mtime,
            'at' => ($this->clock)(),
        ]);
    }

    /**
     * Warns once that a file can't be read, until it is read.
     */
    private function unreadable(string $path): void
    {
        isset($this->unreadable[$path]) or $this->logger->warning('phpspy: %s can not be read.', \basename($path));
        self::keep($this->unreadable, $path, true);
    }

    private function stop(PhpspyFile $state, FileInfo $file, \Throwable $e): void
    {
        $state->stopped = true;
        // Lines are counted from where the trace is read: the end of the last profile, for a trace that goes on
        $from = $state->start > 0 ? \sprintf(' (its lines counted from byte %d)', $state->start) : '';
        $state->trace->samples() === 0
            ? $this->logger->warning('phpspy: %s is skipped%s: %s', \basename($file->path), $from, $e->getMessage())
            : $this->logger->warning(
                'phpspy: %s is no longer read%s: %s The profile keeps the samples before.',
                \basename($file->path),
                $from,
                $e->getMessage(),
            );
    }
}
