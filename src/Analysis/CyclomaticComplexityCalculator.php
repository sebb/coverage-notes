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
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;

final readonly class CyclomaticComplexityCalculator
{
    /**
     * @param array<array-key, Node\Stmt> $stmts
     */
    public function calculateMethod(array $stmts): int
    {
        return 1 + $this->visitNodes($stmts);
    }

    private function visitValue(mixed $value): int
    {
        if ($value instanceof Node) {
            return $this->visitNode($value);
        }

        if (is_array($value)) {
            return $this->visitNodes($value);
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $nodes
     */
    private function visitNodes(array $nodes): int
    {
        $branches = 0;

        foreach ($nodes as $node) {
            $branches += $this->visitValue($node);
        }

        return $branches;
    }

    private function visitNode(Node $node): int
    {
        if ($node instanceof Function_ || $node instanceof Class_) {
            return 0;
        }

        $branches = $this->isBranchNode($node) ? 1 : 0;

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $branches += $this->visitValue($node->{$subNodeName});
        }

        return $branches;
    }

    private function isBranchNode(Node $node): bool
    {
        return match ($node::class) {
            If_::class,
            ElseIf_::class,
            For_::class,
            Foreach_::class,
            While_::class,
            Do_::class,
            Catch_::class,
            Ternary::class,
            Coalesce::class,
            AssignCoalesce::class,
            BooleanAnd::class,
            BooleanOr::class,
            LogicalAnd::class,
            LogicalOr::class,
            LogicalXor::class => true,
            Case_::class => $node->cond !== null,
            MatchArm::class => $node->conds !== null,
            default => false,
        };
    }
}
