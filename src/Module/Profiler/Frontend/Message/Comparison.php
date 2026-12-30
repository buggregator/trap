<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler\Frontend\Message;

use Buggregator\Trap\Module\Profiler\Frontend\Message\TopFunctions\Func;
use Buggregator\Trap\Module\Profiler\Struct\Peaks;

/**
 * Functions of two profiles side by side: calls, exclusive wall time and memory of each, and the change; the totals of
 * each profile, its peaks, as the UI weighs a change against the whole.
 *
 * @internal
 */
final class Comparison implements \JsonSerializable
{
    /**
     * The number of the functions shown by default: those that changed most.
     */
    public const LIMIT = 100;

    /**
     * The most functions a comparison shows.
     */
    public const MAX_LIMIT = 1000;

    /** @var list<array<non-empty-string, string|int>> */
    private readonly array $functions;

    /** @var int<0, max> The number of the functions of both profiles */
    private readonly int $total;

    /**
     * @param array<string, Func> $base By function names.
     * @param array<string, Func> $compare By function names.
     * @param int<1, max> $limit The most functions shown, up to {@see self::MAX_LIMIT}.
     */
    public function __construct(
        array $base,
        array $compare,
        private readonly Peaks $baseTotals = new Peaks(),
        private readonly Peaks $compareTotals = new Peaks(),
        int $limit = self::LIMIT,
    ) {
        $rows = $wt = $mu = $names = [];
        foreach (\array_keys($base + $compare) as $name) {
            $row = ['function' => (string) $name];
            foreach (['ct', 'excl_wt', 'excl_mu'] as $metric) {
                $a = isset($base[$name]) ? (int) $base[$name]->get($metric) : 0;
                $b = isset($compare[$name]) ? (int) $compare[$name]->get($metric) : 0;
                $row["base_$metric"] = $a;
                $row["compare_$metric"] = $b;
                $row["diff_$metric"] = $b - $a;
            }

            $rows[] = $row;
            $wt[] = \abs($row['diff_excl_wt']);
            $mu[] = \abs($row['diff_excl_mu']);
            $names[] = (string) $name;
        }

        \array_multisort($wt, \SORT_DESC, $mu, \SORT_DESC, $names, \SORT_ASC, $rows);
        $this->total = \count($rows);
        $this->functions = \array_slice($rows, 0, \min($limit, self::MAX_LIMIT));
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'functions' => $this->functions,
            'total' => $this->total,
            'base_totals' => $this->baseTotals,
            'compare_totals' => $this->compareTotals,
        ];
    }
}
