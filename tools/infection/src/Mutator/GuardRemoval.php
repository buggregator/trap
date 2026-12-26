<?php

declare(strict_types=1);

namespace Buggregator\Trap\Infection\Mutator;

use Infection\Mutator\Definition;
use Infection\Mutator\Mutator;
use Infection\Mutator\MutatorCategory;
use PhpParser\Node;

/**
 * Drops the condition of a short-circuit statement guard, so its right-hand side always runs.
 *
 * Infection only inverts such a condition, which breaks both branches at once: a test of either
 * branch kills that mutant. This one breaks only the branch where the guard skips the right-hand
 * side, so it survives unless that branch is asserted too.
 *
 * @implements Mutator<Node\Stmt\Expression>
 */
final class GuardRemoval implements Mutator
{
    public static function getDefinition(): Definition
    {
        return new Definition(
            'Removes the condition of a statement guard written as `$cond and $action` or `$cond or $action`.',
            MutatorCategory::SEMANTIC_REDUCTION,
            null,
            <<<'DIFF'
                - $report === null or $report->release();
                + $report->release();
                DIFF,
        );
    }

    public function getName(): string
    {
        return 'GuardRemoval';
    }

    public function canMutate(Node $node): bool
    {
        return $node instanceof Node\Stmt\Expression
            && (
                $node->expr instanceof Node\Expr\BinaryOp\LogicalAnd
                || $node->expr instanceof Node\Expr\BinaryOp\BooleanAnd
                || $node->expr instanceof Node\Expr\BinaryOp\LogicalOr
                || $node->expr instanceof Node\Expr\BinaryOp\BooleanOr
            );
    }

    /**
     * @psalm-mutation-free
     */
    public function mutate(Node $node): iterable
    {
        \assert($node->expr instanceof Node\Expr\BinaryOp);

        yield new Node\Stmt\Expression($node->expr->right, $node->getAttributes());
    }
}
