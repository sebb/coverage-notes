<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\AssignOp\Coalesce as AssignCoalesce;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\LogicalXor;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;

final readonly class CyclomaticComplexityCalculator
{
    public function __construct(
        private NodeFinder $nodeFinder = new NodeFinder(),
    ) {
    }

    /**
     * @param array<array-key, Node\Stmt> $stmts
     */
    public function calculateMethod(array $stmts): int
    {
        $branches = $this->nodeFinder->find($stmts, static function (Node $node): bool {
            if (
                $node instanceof If_
                || $node instanceof ElseIf_
                || $node instanceof For_
                || $node instanceof Foreach_
                || $node instanceof While_
                || $node instanceof Do_
                || $node instanceof Catch_
                || $node instanceof Ternary
                || $node instanceof Coalesce
                || $node instanceof AssignCoalesce
                || $node instanceof BooleanAnd
                || $node instanceof BooleanOr
                || $node instanceof LogicalAnd
                || $node instanceof LogicalOr
                || $node instanceof LogicalXor
            ) {
                return true;
            }

            if ($node instanceof Case_) {
                return $node->cond !== null;
            }

            if ($node instanceof MatchArm) {
                return $node->conds !== null;
            }

            return false;
        });

        return 1 + count($branches);
    }
}
