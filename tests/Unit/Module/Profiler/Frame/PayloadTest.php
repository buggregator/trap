<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Frame;

use Buggregator\Trap\Module\Profiler\Frame;
use Buggregator\Trap\Module\Profiler\Frame\Payload;
use Buggregator\Trap\Module\Profiler\Frame\Type;
use Buggregator\Trap\Module\Profiler\Pprof\ProfileBuilder as PprofProfileBuilder;
use Buggregator\Trap\Module\Profiler\Speedscope\ProfileBuilder as SpeedscopeProfileBuilder;
use Buggregator\Trap\Module\Profiler\SPX\ProfileBuilder as SpxProfileBuilder;
use Buggregator\Trap\Module\Profiler\Stacks\ProfileBuilder as StacksProfileBuilder;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
use Buggregator\Trap\Module\Profiler\XHProf\ProfileBuilder as XHProfProfileBuilder;
use Buggregator\Trap\Support\Spx\Metadata;
use Buggregator\Trap\Tests\Unit\Module\Profiler\Pprof\Stub\PprofProfile;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Payload::class)]
#[Test]
final class PayloadTest
{
    private const SENTRY = [
        'source' => 'sentry',
        'sampled' => true,
        'samples' => 9,
        'period_ns' => 10_000_000,
        'trace_id' => 't',
        'transaction_id' => 'x',
        'transaction' => 'GET /',
    ];

    /** What `ct` counts and how the samples were taken. */
    private const SAMPLING = ['sampled' => true, 'samples' => true, 'period_ns' => true, 'count_type' => true];

    /** What the profile measures, see {@see Payload::toArray()}. */
    private const MEASURES = self::SAMPLING + ['metrics' => true];

    public function testSentryProfileTellsWhatItSampledThroughTheFrame(): void
    {
        $frame = self::frame(Type::Sentry);

        $data = $frame->payload->toArray();
        $restored = Frame::fromString((string) $frame, $frame->time)->payload->toArray();

        Assert::same(\array_intersect_key($data, self::SENTRY), self::SENTRY);
        Assert::same(\array_intersect_key($restored, self::SENTRY), self::SENTRY);
        Assert::false(\array_key_exists('exporter', $data));
    }

    public function testProfileTellsWhatItMeasuresThroughTheFrame(): void
    {
        // A remote sender sends the frame on to another Trap, which shows it in its web UI and console
        $stacks = new StacksProfileBuilder();
        $cpu = new PprofProfile();
        $cpu->period = 10_000_000;
        $cpu->periodType = ['cpu', 'nanoseconds'];
        $cpu->sample([$cpu->frame('foo'), $cpu->frame('main')], [2, 20_000_000]);
        $heap = new PprofProfile([['inuse_objects', 'count'], ['inuse_space', 'bytes']]);
        $heap->sample([$heap->frame('foo'), $heap->frame('main')], [3, 512]);
        $uncounted = new PprofProfile([['cpu', 'nanoseconds']]);
        $uncounted->period = 10;
        $uncounted->periodType = ['cpu', 'ms'];
        $uncounted->sample([$uncounted->frame('main')], [20_000_000]);
        $spx = Metadata::fromJson('{"enabled_metrics": ["wt"], "called_function_count": 2, "recorded_call_count": 2}');
        $trace = "[events]\n0 1 0\n1 1 1000\n1 0 2000\n0 0 3000\n[functions]\nmain\nfoo\n";
        $payloads = [
            'phpspy' => self::payload(Type::Phpspy, $stacks->phpspy("0 foo /app/a.php:1\n1 <main> /app/a.php:2\n\n", period: 0.01)),
            'collapsed' => self::payload(Type::Collapsed, $stacks->collapsed("<main>;foo 1\n<main> 2\n")),
            'speedscope' => self::payload(Type::Speedscope, (new SpeedscopeProfileBuilder())->createProfile([
                'shared' => ['frames' => [['name' => 'main']]],
                'profiles' => [['type' => 'sampled', 'unit' => 'milliseconds', 'samples' => [[0]], 'weights' => [10]]],
            ], period: 0.01)),
            'pprof cpu' => self::payload(Type::Pprof, self::pprof($cpu)),
            'pprof heap' => self::payload(Type::Pprof, self::pprof($heap)),
            'pprof without counts' => self::payload(Type::Pprof, self::pprof($uncounted)),
            'spx sampled' => self::payload(Type::SPX, (new SpxProfileBuilder())->createProfile($spx, [(string) \gzencode($trace)], samplingPeriod: 100)),
            'spx' => self::payload(Type::SPX, (new SpxProfileBuilder())->createProfile($spx, [(string) \gzencode($trace)])),
            'speedscope evented' => self::payload(Type::Speedscope, (new SpeedscopeProfileBuilder())->createProfile([
                'shared' => ['frames' => [['name' => 'main']]],
                'profiles' => [['type' => 'evented', 'unit' => 'milliseconds', 'startValue' => 0, 'endValue' => 5, 'events' => [
                    ['type' => 'O', 'frame' => 0, 'at' => 0],
                    ['type' => 'C', 'frame' => 0, 'at' => 5],
                ]]],
            ])),
            'sentry' => self::frame(Type::Sentry)->payload,
            'xhprof' => self::payload(Type::XHProf, (new XHProfProfileBuilder())->createProfile(calls: [
                'main()' => ['ct' => 1, 'wt' => 100, 'cpu' => 90, 'mu' => 2048, 'pmu' => 4096],
            ])),
        ];

        $sent = [];
        $received = [];
        foreach ($payloads as $name => $payload) {
            $frame = new Frame($payload);
            $restored = Frame::fromString((string) $frame, $frame->time)->payload;
            $sent[$name] = [$payload->countType(), \array_intersect_key($payload->toArray(), self::MEASURES)];
            $received[$name] = [$restored->countType(), \array_intersect_key($restored->toArray(), self::MEASURES)];
        }

        Assert::same($received, $sent);
    }

    public function testFrameWithoutWhatItMeasuresCountsByItsType(): void
    {
        // A Trap of an older version sends neither the fields nor the metadata they come from
        $peaks = ['ct' => 2, 'wt' => 0, 'cpu' => 0, 'mu' => 0, 'pmu' => 0];
        $phpspy = Payload::fromArray(['type' => Type::Phpspy->value, 'date' => 0, 'tags' => [], 'peaks' => $peaks]);
        $pprof = Payload::fromArray(['type' => Type::Pprof->value, 'date' => 0, 'tags' => [], 'peaks' => $peaks, 'count_type' => 'inuse_objects']);
        $xhprof = Payload::fromArray(['type' => Type::XHProf->value, 'date' => 0, 'tags' => [], 'peaks' => $peaks]);

        Assert::same([$phpspy->countType(), $pprof->countType(), $xhprof->countType()], [Payload::SAMPLES, 'inuse_objects', null]);
        Assert::same(\array_intersect_key($phpspy->toArray(), self::MEASURES), ['sampled' => true, 'samples' => 2]);
    }

    public function testFrameDropsWhatItCantMeasure(): void
    {
        $data = ['type' => Type::XHProf->value, 'date' => 0, 'tags' => [], 'peaks' => ['ct' => 2, 'wt' => 5, 'cpu' => 0, 'mu' => 0, 'pmu' => 0]];

        $payload = Payload::fromArray($data + ['sampled' => 'yes', 'samples' => -1, 'count_type' => '', 'metrics' => ['bogus']]);

        Assert::null($payload->countType());
        Assert::same(\array_intersect_key($payload->toArray(), self::MEASURES), ['metrics' => ['wt']]);
    }

    public function testOtherProfileKeepsTheSentryFieldsOut(): void
    {
        // A client of another format may send any metadata: the web UI would label the profile as Sentry's
        $data = self::frame(Type::XHProf)->payload->toArray();

        Assert::same(\array_intersect_key($data, self::SENTRY), []);
    }

    public function testCallProfileTellsItsMetricsOnly(): void
    {
        $profile = (new XHProfProfileBuilder())->createProfile(calls: [
            'main()' => ['ct' => 1, 'wt' => 100, 'cpu' => 90, 'mu' => 2048, 'pmu' => 4096],
            'main()==>foo' => ['ct' => 3, 'wt' => 60, 'cpu' => 50, 'mu' => 1024, 'pmu' => 1024],
        ]);

        $data = self::payload(Type::XHProf, $profile)->toArray();

        Assert::same($data['metrics'], ['wt', 'cpu', 'mu', 'pmu']);
        Assert::same(\array_intersect_key($data, self::SAMPLING), []);
    }

    public function testStackSamplesTellTheSamplesAndThePeriod(): void
    {
        $builder = new StacksProfileBuilder();
        $traces = "0 foo /app/a.php:1\n1 <main> /app/a.php:2\n\n0 <main> /app/a.php:3\n\n";

        $timed = self::payload(Type::Phpspy, $builder->phpspy($traces, period: 0.0101))->toArray();
        $counted = self::payload(Type::Collapsed, $builder->collapsed("<main>;foo 1\n<main> 2\n"))->toArray();

        Assert::same(\array_intersect_key($timed, self::SAMPLING), ['sampled' => true, 'samples' => 2, 'period_ns' => 10_100_000]);
        Assert::same($timed['metrics'], ['wt']);
        Assert::same(\array_intersect_key($counted, self::SAMPLING), ['sampled' => true, 'samples' => 3]);
        Assert::false(\array_key_exists('metrics', $counted));
    }

    public function testSampledSpeedscopeTellsItsPeriod(): void
    {
        $profile = (new SpeedscopeProfileBuilder())->createProfile([
            'shared' => ['frames' => [['name' => 'main'], ['name' => 'foo']]],
            'profiles' => [['type' => 'sampled', 'unit' => 'milliseconds', 'samples' => [[0, 1], [0]], 'weights' => [20, 10]]],
        ], period: 0.01);

        $data = self::payload(Type::Speedscope, $profile)->toArray();

        Assert::same(\array_intersect_key($data, self::SAMPLING), ['sampled' => true, 'samples' => 3, 'period_ns' => 10_000_000]);
    }

    public function testPprofTellsWhatItsSamplesCount(): void
    {
        $cpu = new PprofProfile();
        $cpu->period = 10_000_000;
        $cpu->periodType = ['cpu', 'nanoseconds'];
        $cpu->sample([$cpu->frame('foo'), $cpu->frame('main')], [2, 20_000_000]);
        $heap = new PprofProfile([['inuse_objects', 'count'], ['inuse_space', 'bytes']]);
        $heap->period = 524_288;
        $heap->periodType = ['space', 'bytes'];
        $heap->sample([$heap->frame('foo'), $heap->frame('main')], [3, 512]);

        $cpuData = self::payload(Type::Pprof, self::pprof($cpu))->toArray();
        $heapData = self::payload(Type::Pprof, self::pprof($heap))->toArray();

        Assert::same(\array_intersect_key($cpuData, self::SAMPLING), ['sampled' => true, 'samples' => 2, 'period_ns' => 10_000_000]);
        Assert::same(\array_intersect_key($heapData, self::SAMPLING), ['count_type' => 'inuse_objects']);
        Assert::same($heapData['metrics'], ['mu']);
    }

    public function testPprofWithoutCountsTellsNoSamples(): void
    {
        // Its records may each aggregate many samples
        $pprof = new PprofProfile([['cpu', 'nanoseconds']]);
        $pprof->period = 10;
        $pprof->periodType = ['cpu', 'ms'];
        $pprof->sample([$pprof->frame('foo'), $pprof->frame('main')], [20_000_000]);

        $data = self::payload(Type::Pprof, self::pprof($pprof))->toArray();

        Assert::same(\array_intersect_key($data, self::SAMPLING), ['sampled' => true, 'period_ns' => 10_000_000]);
    }

    public function testPeriodPastTheIntegersTellsNoPeriod(): void
    {
        $profile = (new SpeedscopeProfileBuilder())->createProfile([
            'shared' => ['frames' => [['name' => 'main']]],
            'profiles' => [['type' => 'sampled', 'unit' => 'none', 'samples' => [[0]], 'weights' => [1]]],
        ], period: 1e12);
        $profile->metadata['period'] = 1e12;

        $data = self::payload(Type::Speedscope, $profile)->toArray();

        Assert::false(\array_key_exists('period_ns', $data));
    }

    public function testSampledSpxCountsSampledCalls(): void
    {
        $spx = Metadata::fromJson('{"enabled_metrics": ["wt"], "called_function_count": 2, "recorded_call_count": 2}');
        $trace = "[events]\n0 1 0\n1 1 1000\n1 0 2000\n0 0 3000\n[functions]\nmain\nfoo\n";
        $profile = (new SpxProfileBuilder())->createProfile($spx, [(string) \gzencode($trace)], samplingPeriod: 100);

        $data = self::payload(Type::SPX, $profile)->toArray();

        Assert::same(\array_intersect_key($data, self::SAMPLING), ['count_type' => Payload::SAMPLED_CALLS]);
    }

    public function testSentryProfileKeepsItsOwnSampleCount(): void
    {
        $data = self::frame(Type::Sentry)->payload->toArray();

        Assert::same($data['samples'], 9);
        Assert::same($data['period_ns'], 10_000_000);
    }

    private static function payload(Type $type, Profile $profile): Payload
    {
        return Payload::new($type, static fn(): Profile => $profile);
    }

    private static function pprof(PprofProfile $pprof): Profile
    {
        $builder = new PprofProfileBuilder();

        return $builder->createProfile($builder->decode($pprof->encode()));
    }

    private static function frame(Type $type): Frame
    {
        $profile = new Profile(metadata: self::SENTRY + ['exporter' => 'sentry', 'hostname' => 'h']);

        return new Frame(Payload::new($type, static fn(): Profile => $profile));
    }
}
