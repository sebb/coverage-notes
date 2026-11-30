<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;

final readonly class TypeCoverageCalculator
{
    private const array RETURNLESS_METHODS = ['__construct', '__destruct', '__clone'];

    public function __construct(
        private NodeFinder $nodeFinder = new NodeFinder(),
    ) {
    }

    /**
     * @param array<array-key, Stmt> $stmts
     */
    public function calculateFile(array $stmts): TypeCoverageMetrics
    {
        $metrics = TypeCoverageMetrics::fromBuckets(
            params: new TypeBucket(0, 0),
            returns: new TypeBucket(0, 0),
            properties: $this->countProperties($stmts),
            constants: $this->countConstants($stmts),
        );

        foreach ($this->nodeFinder->findInstanceOf($stmts, FunctionLike::class) as $functionLike) {
            $metrics = $metrics->add($this->countFunctionLike($functionLike));
        }

        return $metrics;
    }

    /**
     * @param array<array-key, Stmt> $stmts
     */
    private function countProperties(array $stmts): TypeBucket
    {
        $typed = 0;
        $total = 0;

        foreach ($this->nodeFinder->findInstanceOf($stmts, Property::class) as $property) {
            $count = count($property->props);
            $total += $count;
            if ($property->type !== null) {
                $typed += $count;
            }
        }

        return new TypeBucket($typed, $total);
    }

    /**
     * @param array<array-key, Stmt> $stmts
     */
    private function countConstants(array $stmts): TypeBucket
    {
        $typed = 0;
        $total = 0;

        foreach ($this->nodeFinder->findInstanceOf($stmts, ClassConst::class) as $classConst) {
            $count = count($classConst->consts);
            $total += $count;
            if ($classConst->type !== null) {
                $typed += $count;
            }
        }

        return new TypeBucket($typed, $total);
    }

    private function countFunctionLike(FunctionLike $functionLike): TypeCoverageMetrics
    {
        $paramsTyped = 0;
        $paramsTotal = 0;
        $promotedTyped = 0;
        $promotedTotal = 0;

        foreach ($functionLike->getParams() as $param) {
            $isTyped = $param->type !== null ? 1 : 0;

            if ($param->isPromoted()) {
                ++$promotedTotal;
                $promotedTyped += $isTyped;
            } else {
                ++$paramsTotal;
                $paramsTyped += $isTyped;
            }
        }

        return TypeCoverageMetrics::fromBuckets(
            params: new TypeBucket($paramsTyped, $paramsTotal),
            returns: $this->countReturn($functionLike),
            properties: new TypeBucket($promotedTyped, $promotedTotal),
            constants: new TypeBucket(0, 0),
        );
    }

    private function countReturn(FunctionLike $functionLike): TypeBucket
    {
        if (
            $functionLike instanceof ClassMethod
            && in_array(strtolower($functionLike->name->toString()), self::RETURNLESS_METHODS, true)
        ) {
            return new TypeBucket(0, 0);
        }

        return new TypeBucket($functionLike->getReturnType() !== null ? 1 : 0, 1);
    }
}
