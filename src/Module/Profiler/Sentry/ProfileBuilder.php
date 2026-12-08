<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Sentry;

use Buggregator\Trap\Module\Profiler\Speedscope\ProfileBuilder as SpeedscopeBuilder;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Support\TimeSlice;

/**
 * Builds a profile from the `profile` item of a Sentry envelope, format version 1: the samples the Sentry SDK took
 * of one transaction, such as the ones sentry-php takes with Excimer every 10 ms.
 *
 * The samples carry stacks and the time they were taken at, so the profile has wall time only: a sample stands
 * for the time until the next one, the last one for the mean interval. `ct` counts the samples.
 * Samples of other threads than the transaction's one are skipped.
 * Samples all taken at once make no profile.
 *
 * The samples are read as a speedscope sampled profile: function names, file-scope code and the node limit
 * work as for Excimer's own profiles.
 *
 * @link https://develop.sentry.dev/sdk/data-model/envelope-items/#profile
 *
 * @internal
 */
final class ProfileBuilder
{
    public function __construct(
        private readonly SpeedscopeBuilder $speedscope,
    ) {}

    /**
     * @param \DateTimeImmutable $time When the profile came; its date when the item has no valid `timestamp`.
     * @param TimeSlice|null $timeSlice Lets other fibers run during a long build.
     *
     * @return Profile|null Null for fewer than two samples, or all taken at once: they make no interval.
     *
     * @throws \InvalidArgumentException When the item is not a valid sampled profile.
     */
    public function createProfile(array $item, \DateTimeImmutable $time, ?TimeSlice $timeSlice = null): ?Profile
    {
        /** @var mixed $version */
        $version = $item['version'] ?? '1';
        $version === '1' || $version === 1
            or throw new \InvalidArgumentException('Unsupported profile version: ' . SpeedscopeBuilder::describe($version) . '.');

        /** @var mixed $profile */
        $profile = $item['profile'] ?? null;
        \is_array($profile) or throw new \InvalidArgumentException('No `profile` object in the item.');
        $frames = self::lists($profile, 'frames');
        $stacks = self::lists($profile, 'stacks');
        $samples = self::lists($profile, 'samples');

        /** @var mixed $transaction */
        $transaction = $item['transaction'] ?? null;
        $transaction = \is_array($transaction) ? $transaction : [];
        $thread = self::text($transaction['active_thread_id'] ?? null);

        /** @var list<array{int, int}> $taken Stack index and the nanoseconds since the start */
        $taken = [];
        /** @var mixed $sample */
        foreach ($samples as $sample) {
            if (!\is_array($sample)) {
                continue;
            }

            // Without the thread of the transaction, the first one sampled: the gaps between the samples of
            // several threads are no durations
            $sampleThread = self::text($sample['thread_id'] ?? null);
            $thread ??= $sampleThread;
            if ($sampleThread !== null && $sampleThread !== $thread) {
                continue;
            }

            /** @var mixed $stack */
            $stack = $sample['stack_id'] ?? null;
            $elapsed = self::text($sample['elapsed_since_start_ns'] ?? null);
            if (\is_int($stack) && \is_array($stacks[$stack] ?? null) && $elapsed !== null && \ctype_digit($elapsed)) {
                $taken[] = [$stack, (int) $elapsed];
            }
        }

        if (\count($taken) < 2) {
            return null;
        }

        \usort($taken, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
        $last = \count($taken) - 1;
        $period = \intdiv($taken[$last][1] - $taken[0][1], $last);
        if ($period === 0) {
            return null;
        }

        $weights = [];
        $paths = [];
        foreach ($taken as $i => [$stack, $elapsed]) {
            $weights[] = $i < $last ? $taken[$i + 1][1] - $elapsed : $period;
            // Sentry lists a stack from the leaf, speedscope from the root
            $paths[] = \array_reverse(self::frameIndexes($stacks[$stack], \count($frames)));
        }

        $traceId = self::text($transaction['trace_id'] ?? null);
        $transactionId = self::text($transaction['id'] ?? null);
        $name = self::text($transaction['name'] ?? null);
        $tags = \array_filter([
            'sentry.trace_id' => $traceId,
            'sentry.transaction_id' => $transactionId,
            'environment' => self::text($item['environment'] ?? null),
            'release' => self::text($item['release'] ?? null),
            'platform' => self::text($item['platform'] ?? null),
        ], static fn(?string $value): bool => $value !== null);
        $metadata = [
            'app_name' => $name ?? 'Sentry profile',
            'source' => 'sentry',
            'sampled' => true,
            // A sample taken at the same time as the next one lasts nothing, and the profile leaves it out
            'samples' => \count(\array_filter($weights)),
            'period_ns' => $period,
        ];
        $traceId === null or $metadata['trace_id'] = $traceId;
        $transactionId === null or $metadata['transaction_id'] = $transactionId;
        $name === null or $metadata['transaction'] = $name;

        return $this->speedscope->createProfile(
            [
                '$schema' => SpeedscopeBuilder::SCHEMA,
                'exporter' => 'sentry',
                'shared' => ['frames' => \array_map(self::frame(...), $frames)],
                'profiles' => [[
                    'type' => 'sampled',
                    'unit' => 'nanoseconds',
                    'startValue' => 0,
                    'endValue' => $taken[$last][1] + $period,
                    'samples' => $paths,
                    'weights' => $weights,
                ]],
            ],
            self::date($item['timestamp'] ?? null) ?? $time,
            $metadata,
            $tags,
            timeSlice: $timeSlice,
        );
    }

    /**
     * @param non-empty-string $key
     *
     * @return list<mixed>
     */
    private static function lists(array $profile, string $key): array
    {
        /** @var mixed $list */
        $list = $profile[$key] ?? null;
        \is_array($list) && \array_is_list($list)
            or throw new \InvalidArgumentException("No `profile.$key` list in the item.");

        return $list;
    }

    /**
     * @param int<0, max> $count Frames in the profile.
     *
     * @return list<int<0, max>> The indexes of existing frames.
     */
    private static function frameIndexes(mixed $stack, int $count): array
    {
        $indexes = [];
        /** @var mixed $index */
        foreach (\is_array($stack) ? $stack : [] as $index) {
            \is_int($index) && $index >= 0 && $index < $count and $indexes[] = $index;
        }

        return $indexes;
    }

    /**
     * A speedscope frame: the function, or the file and line of code outside a function.
     *
     * @return array{name: string, file: string}
     */
    private static function frame(mixed $frame): array
    {
        $frame = \is_array($frame) ? $frame : [];
        $file = self::text($frame['filename'] ?? null) ?? self::text($frame['abs_path'] ?? null) ?? '';
        /** @var mixed $line */
        $line = $frame['lineno'] ?? null;
        $name = self::text($frame['function'] ?? null)
            ?? ($file === '' ? '' : (\is_int($line) ? "$file:$line" : $file));

        return ['name' => $name, 'file' => $file];
    }

    /**
     * SDKs send IDs as strings or numbers.
     *
     * @return non-empty-string|null
     */
    private static function text(mixed $value): ?string
    {
        $value = \is_string($value) || \is_int($value) ? \trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * An RFC 3339 time, as the SDKs send it.
     */
    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)
            || \preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)$/i', $value) !== 1
        ) {
            return null;
        }

        $date = \date_create_immutable($value);
        return $date === false ? null : $date;
    }
}
