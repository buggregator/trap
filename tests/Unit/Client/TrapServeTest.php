<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client;

use Buggregator\Trap\Client\Api\Process;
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
     * The HTTP API answers on the port anyway: the MCP server runs only when asked for, right after the UI.
     */
    public function runsTheMcpServerOnlyWhenAskedFor(): void
    {
        $parameters = self::describe(new \ReflectionMethod(TrapHandle::class, 'serve'));
        $names = \array_column($parameters, 0);
        $ui = \array_search('ui', $names, true);
        $token = \array_search('token', $names, true);
        \assert(\is_int($ui) && \is_int($token));

        Assert::same($parameters[$ui + 1], ['mcp', 'bool', false, false]);
        Assert::same($parameters[$token], ['token', '?string', false, null]);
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
