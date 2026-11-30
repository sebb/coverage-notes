<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\While_;

final readonly class CognitiveComplexityCalculator
{
    /**
     * @param array<array-key, Stmt> $stmts
     */
    public function calculateMethod(array $stmts, ?string $functionName = null, bool $isMethod = true): int
    {
        return $this->visitNodes($stmts, nesting: 0, functionName: $functionName, isMethod: $isMethod, lastBooleanKind: null);
    }

    private function visitValue(
        mixed $value,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string $lastBooleanKind,
    ): int {
        if ($value instanceof Node) {
            return $this->visitNode($value, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        if (is_array($value)) {
            return $this->visitNodes($value, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $nodes
     */
    private function visitNodes(
        array $nodes,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string $lastBooleanKind,
    ): int {
        $score = 0;

        foreach ($nodes as $node) {
            $score += $this->visitValue($node, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        return $score;
    }

    private function visitNode(
        Node $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string $lastBooleanKind,
    ): int {
        if ($node instanceof If_) {
            return $this->visitIf($node, $nesting, $functionName, $isMethod, isElseIf: false);
        }

        if ($node instanceof Switch_) {
            return 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->cases, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Match_) {
            return 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->arms, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof For_) {
            return 1 + $nesting
                + $this->visitValue($node->init, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->loop, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Foreach_) {
            return 1 + $nesting
                + $this->visitValue($node->expr, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->keyVar, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->valueVar, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof While_) {
            return 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Do_) {
            return 1 + $nesting
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null)
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null);
        }

        if ($node instanceof Catch_) {
            return 1 + $nesting
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Ternary) {
            return 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->if, $nesting + 1, $functionName, $isMethod, null)
                + $this->visitValue($node->else, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Closure) {
            return $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof ArrowFunction) {
            return $this->visitValue($node->expr, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node instanceof Class_) {
            return $this->visitValue($node->stmts, $nesting + 1, null, true, null);
        }

        if ($node instanceof Goto_) {
            return 1;
        }

        if ($node instanceof Break_ || $node instanceof Continue_) {
            return $node->num instanceof Int_ && $node->num->value > 1 ? 1 : 0;
        }

        if ($node instanceof BooleanAnd || $node instanceof LogicalAnd || $node instanceof BooleanOr || $node instanceof LogicalOr) {
            $kind = ($node instanceof BooleanAnd || $node instanceof LogicalAnd) ? 'and' : 'or';
            $score = $lastBooleanKind !== $kind ? 1 : 0;

            return $score
                + $this->visitValue($node->left, $nesting, $functionName, $isMethod, $kind)
                + $this->visitValue($node->right, $nesting, $functionName, $isMethod, $kind);
        }

        $score = $this->isDirectRecursion($node, $functionName, $isMethod) ? 1 : 0;

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $score += $this->visitValue($node->{$subNodeName}, $nesting, $functionName, $isMethod, null);
        }

        return $score;
    }

    private function visitIf(
        If_ $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        bool $isElseIf,
    ): int {
        $score = ($isElseIf ? 1 : 1 + $nesting)
            + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
            + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null);

        foreach ($node->elseifs as $elseif) {
            $score += 1
                + $this->visitValue($elseif->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($elseif->stmts, $nesting + 1, $functionName, $isMethod, null);
        }

        if ($node->else !== null) {
            $score += $this->visitElse($node->else, $nesting, $functionName, $isMethod);
        }

        return $score;
    }

    private function visitElse(
        Else_ $else,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        if (count($else->stmts) === 1 && $else->stmts[0] instanceof If_) {
            return $this->visitIf($else->stmts[0], $nesting, $functionName, $isMethod, isElseIf: true);
        }

        return 1 + $this->visitValue($else->stmts, $nesting + 1, $functionName, $isMethod, null);
    }

    private function isDirectRecursion(Node $node, ?string $functionName, bool $isMethod): bool
    {
        if ($functionName === null || $functionName === '') {
            return false;
        }

        $target = strtolower($functionName);

        if ($isMethod && $node instanceof MethodCall) {
            return $node->var instanceof Variable
                && $node->var->name === 'this'
                && $node->name instanceof Identifier
                && strtolower($node->name->toString()) === $target;
        }

        if ($isMethod && $node instanceof StaticCall) {
            return $node->class instanceof Name
                && in_array(strtolower($node->class->toString()), ['self', 'static'], true)
                && $node->name instanceof Identifier
                && strtolower($node->name->toString()) === $target;
        }

        if (!$isMethod && $node instanceof FuncCall) {
            return $node->name instanceof Name
                && strtolower($node->name->getLast()) === $target;
        }

        return false;
    }
}
