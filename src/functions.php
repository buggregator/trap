<?php

declare(strict_types=1);

use Buggregator\Trap\Client\Caster\EnumValue;
use Buggregator\Trap\Client\Caster\ProtobufCaster;
use Buggregator\Trap\Client\Caster\Trace;
use Buggregator\Trap\Client\Caster\TraceCaster;
use Buggregator\Trap\Client\Caster\TraceFile;
use Buggregator\Trap\Client\TrapHandle;
use Buggregator\Trap\Client\TrapHandle\StackTrace;
use Google\Protobuf\Internal\MapField;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\Internal\RepeatedField as InternalRepeatedField;
use Google\Protobuf\RepeatedField;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;

try {
    /**
     * Dumps the values to the local server once the returned handle is destroyed.
     * Without values nothing is dumped, so `trap()` reaches the static helpers of {@see TrapHandle}:
     * `trap()::logger()`, `trap()::profile()`, `trap()::client()`, `trap()::serve()`.
     */
    function trap(mixed ...$values): TrapHandle
    {
        /** @psalm-suppress InternalMethod */
        return TrapHandle::fromArray($values);
    }

    StackTrace::$facades['trap'] = true;
} catch (\Throwable $e) {
    // do nothing
}

try {
    /**
     * Send values into Buggregator and return the first value.
     *
     * When arguments are passed it equals to {@see \trap()} with `->return()` method call.
     * When no arguments passed, it calculates ticks, time between the last `tr()` call and memory usage.
     *
     */
    function tr(mixed ...$values): mixed
    {
        /** @var int<-1, max> $counter */
        static $counter = -1;
        /** @var float $time */
        static $time = 0.0;

        ++$counter;

        $previous = $time;
        $mem = $time = \microtime(true);
        try {
            if ($values === []) {
                /** @var int<0, max> $memory */
                $memory = \memory_get_usage();
                /** @psalm-suppress InternalMethod */
                return TrapHandle::fromTicker(
                    $counter,
                    $counter === 0 ? 0 : $mem - $previous,
                    $memory,
                )->return();
            }

            /** @psalm-suppress InternalMethod */
            return TrapHandle::fromArray($values)->return();
        } finally {
            $mem === $time and $time = \microtime(true);
        }
    }

    StackTrace::$facades['tr'] = true;

    /**
     * Send values into Buggregator and die.
     *
     * When no arguments passed, it works like {@see \tr()}.
     *
     * @codeCoverageIgnore
     */
    function td(mixed ...$values): never
    {
        tr(...$values);
        /** @psalm-suppress ForbiddenCode */
        die;
    }

    StackTrace::$facades['td'] = true;
} catch (\Throwable $e) {
    // do nothing
}

/**
 * Register the var-dump caster for protobuf messages
 */
if (\class_exists(AbstractCloner::class)) {
    /** @psalm-suppress UnsupportedPropertyReferenceUsage */
    $casters = &AbstractCloner::$defaultCasters;
    /**
     * Define var-dump related casters for protobuf messages and traces.
     *
     * @var array<non-empty-string, callable> $casters
     */
    $casters[Message::class] ??= [ProtobufCaster::class, 'cast'];
    /** @psalm-suppress DeprecatedClass The internal name is the real class in google/protobuf 3.x */
    $casters[InternalRepeatedField::class] ??= [ProtobufCaster::class, 'castRepeated'];
    $casters[RepeatedField::class] ??= [ProtobufCaster::class, 'castRepeated'];
    $casters[MapField::class] ??= [ProtobufCaster::class, 'castMap'];
    $casters[EnumValue::class] ??= [ProtobufCaster::class, 'castEnum'];
    $casters[Trace::class] = [TraceCaster::class, 'cast'];
    $casters[TraceFile::class] = [TraceCaster::class, 'castLine'];

    unset($casters);
}

/** @psalm-suppress InternalClass The package bootstrap runs in the root namespace */
\stream_filter_register(
    \Buggregator\Trap\Support\Stream\Base64DecodeFilter::FILTER_NAME,
    \Buggregator\Trap\Support\Stream\Base64DecodeFilter::class,
);

/** @psalm-suppress InternalClass The package bootstrap runs in the root namespace */
\stream_filter_register(
    \Buggregator\Trap\Support\Stream\QuotedPrintableDecodeFilter::FILTER_NAME,
    \Buggregator\Trap\Support\Stream\QuotedPrintableDecodeFilter::class,
);
