<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Profiler\Compaction;

use Buggregator\Trap\Module\Profiler\Compaction\NodeBudget;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(NodeBudget::class)]
#[Test]
final class NodeBudgetTest
{
    public function testDividesFreeMemoryLessHeadroom(): void
    {
        $limit = 512 << 20;
        $usage = 40 << 20;

        $nodes = NodeBudget::nodes('512M', $usage);

        $free = $limit - $usage - (int) ($limit * 0.1) - NodeBudget::RESERVE;
        Assert::same($nodes, \intdiv($free, NodeBudget::BYTES_PER_NODE));
    }

    /**
     * A share is taken of the free memory, not of the node limit: a large limit gives each share the most nodes.
     */
    public function testShareIsOfTheFreeMemory(): void
    {
        $usage = 40 << 20;

        Assert::same(NodeBudget::nodes('512M', $usage, share: 8), \intdiv(NodeBudget::nodes('512M', $usage), 8));
        Assert::same(NodeBudget::nodes('64G', 0, share: 8), NodeBudget::MAX_NODES);
    }

    public function testGivesMinimumWhenMemoryIsShort(): void
    {
        Assert::same(NodeBudget::nodes('128M', 120 << 20), NodeBudget::MIN_NODES);
    }

    public function testGivesMinimumWhenLimitIsUnreadable(): void
    {
        Assert::same(NodeBudget::nodes('lots', 0), NodeBudget::MIN_NODES);
        Assert::same(NodeBudget::nodes('-2', 0), NodeBudget::MIN_NODES);
    }

    public function testReadsHexadecimalLimit(): void
    {
        Assert::same(NodeBudget::nodes('0x20000000', 40 << 20), NodeBudget::nodes('512M', 40 << 20));
    }

    public function testGivesMaximumWithoutLimit(): void
    {
        Assert::same(NodeBudget::nodes('-1', 1 << 30), NodeBudget::MAX_NODES);
        Assert::same(NodeBudget::nodes('64G', 0), NodeBudget::MAX_NODES);
    }
}
