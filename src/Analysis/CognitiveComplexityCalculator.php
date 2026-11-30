<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp;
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
use PhpParser\Node\Stmt\Function_;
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
        return match ($node::class) {
            If_::class => $this->visitIf($node, $nesting, $functionName, $isMethod, isElseIf: false),
            Switch_::class => 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->cases, $nesting + 1, $functionName, $isMethod, null),
            Match_::class => 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->arms, $nesting + 1, $functionName, $isMethod, null),
            For_::class => 1 + $nesting
                + $this->visitValue($node->init, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->loop, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null),
            Foreach_::class => 1 + $nesting
                + $this->visitValue($node->expr, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->keyVar, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->valueVar, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null),
            While_::class => 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null),
            Do_::class => 1 + $nesting
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null)
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null),
            Catch_::class => 1 + $nesting
                + $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null),
            Ternary::class => 1 + $nesting
                + $this->visitValue($node->cond, $nesting, $functionName, $isMethod, null)
                + $this->visitValue($node->if, $nesting + 1, $functionName, $isMethod, null)
                + $this->visitValue($node->else, $nesting + 1, $functionName, $isMethod, null),
            Closure::class => $this->visitValue($node->stmts, $nesting + 1, $functionName, $isMethod, null),
            ArrowFunction::class => $this->visitValue($node->expr, $nesting + 1, $functionName, $isMethod, null),
            Class_::class, Function_::class => 0,
            Goto_::class => 1,
            Break_::class, Continue_::class => $node->num instanceof Int_ && $node->num->value > 1 ? 1 : 0,
            BooleanAnd::class, LogicalAnd::class => $this->visitBooleanOp($node, 'and', $nesting, $functionName, $isMethod, $lastBooleanKind),
            BooleanOr::class, LogicalOr::class => $this->visitBooleanOp($node, 'or', $nesting, $functionName, $isMethod, $lastBooleanKind),
            default => $this->visitDefaultNode($node, $nesting, $functionName, $isMethod),
        };
    }

    private function visitBooleanOp(
        BinaryOp $node,
        string $kind,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string $lastBooleanKind,
    ): int {
        $score = $lastBooleanKind !== $kind ? 1 : 0;

        return $score
            + $this->visitValue($node->left, $nesting, $functionName, $isMethod, $kind)
            + $this->visitValue($node->right, $nesting, $functionName, $isMethod, $kind);
    }

    private function visitDefaultNode(
        Node $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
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
        if (
            count($else->stmts) === 1
            && $else->stmts[0] instanceof If_
            && $else->getEndTokenPos() >= 0
            && $else->getEndTokenPos() === $else->stmts[0]->getEndTokenPos()
        ) {
            return $this->visitIf($else->stmts[0], $nesting, $functionName, $isMethod, isElseIf: true);
        }

        return 1 + $this->visitValue($else->stmts, $nesting + 1, $functionName, $isMethod, null);
    }

    private function isDirectRecursion(Node $node, ?string $functionName, bool $isMethod): bool
    {
        if ($functionName === null || $functionName === '') {
            return false;
        }

        $target = strtolower(ltrim($functionName, '\\'));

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

        if (!$isMethod && $node instanceof FuncCall && $node->name instanceof Name) {
            $resolvedName = $node->name->getAttribute('namespacedName');
            $calledName = $resolvedName instanceof Name
                ? $resolvedName->toString()
                : $node->name->toString();

            return strtolower(ltrim($calledName, '\\')) === $target;
        }

        return false;
    }
}
