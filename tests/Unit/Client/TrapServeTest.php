<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client;

use Buggregator\Trap\Client\Mcp\Process;
use Buggregator\Trap\Client\TrapHandle;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * `trap()::serve()` declares the parameters of {@see Process::start()}: names, order, types and defaults. That it passes
 * each on is checked by the acceptance `ProcessTest`.
 */
#[Test]
#[Covers(TrapHandle::class)]
final class TrapServeTest
{
    public function declaresTheParametersOfProcessStart(): void
    {
        $serve = new \ReflectionMethod(TrapHandle::class, 'serve');
        $start = new \ReflectionMethod(Process::class, 'start');

        Assert::true($serve->isStatic());
        Assert::same((string) $serve->getReturnType(), Process::class);
        Assert::same(self::describe($serve), self::describe($start));
    }

    /**
     * @return list<array{string, string, bool, mixed}>
     */
    private static function describe(\ReflectionMethod $method): array
    {
        return \array_map(
            static fn(\ReflectionParameter $p): array => [
                $p->getName(),
                (string) $p->getType(),
                $p->isVariadic(),
                $p->isDefaultValueAvailable() ? $p->getDefaultValue() : 'no default',
            ],
            $method->getParameters(),
        );
    }
}
