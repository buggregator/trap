<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Frame;

use Buggregator\Trap\Module\Profiler\Frame;
use Buggregator\Trap\Module\Profiler\Frame\Payload;
use Buggregator\Trap\Module\Profiler\Frame\Type;
use Buggregator\Trap\Module\Profiler\Struct\Profile;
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

    public function testSentryProfileTellsWhatItSampledThroughTheFrame(): void
    {
        $frame = self::frame(Type::Sentry);

        $data = $frame->payload->toArray();
        $restored = Frame::fromString((string) $frame, $frame->time)->payload->toArray();

        Assert::same(\array_intersect_key($data, self::SENTRY), self::SENTRY);
        Assert::same(\array_intersect_key($restored, self::SENTRY), self::SENTRY);
        Assert::false(\array_key_exists('exporter', $data));
    }

    public function testOtherProfileKeepsTheSentryFieldsOut(): void
    {
        // A client of another format may send any metadata: the web UI would label the profile as Sentry's
        $data = self::frame(Type::XHProf)->payload->toArray();

        Assert::same(\array_intersect_key($data, self::SENTRY), []);
    }

    private static function frame(Type $type): Frame
    {
        $profile = new Profile(metadata: self::SENTRY + ['exporter' => 'sentry', 'hostname' => 'h']);

        return new Frame(Payload::new($type, static fn(): Profile => $profile));
    }
}
