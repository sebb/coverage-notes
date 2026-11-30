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
        $paramsTyped = 0;
        $paramsTotal = 0;
        $returnsTyped = 0;
        $returnsTotal = 0;
        $propertiesTyped = 0;
        $propertiesTotal = 0;
        $constantsTyped = 0;
        $constantsTotal = 0;

        foreach ($this->nodeFinder->findInstanceOf($stmts, Property::class) as $property) {
            foreach ($property->props as $_) {
                ++$propertiesTotal;
                if ($property->type !== null) {
                    ++$propertiesTyped;
                }
            }
        }

        foreach ($this->nodeFinder->findInstanceOf($stmts, ClassConst::class) as $classConst) {
            foreach ($classConst->consts as $_) {
                ++$constantsTotal;
                if ($classConst->type !== null) {
                    ++$constantsTyped;
                }
            }
        }

        foreach ($this->nodeFinder->findInstanceOf($stmts, FunctionLike::class) as $functionLike) {
            foreach ($functionLike->getParams() as $param) {
                if ($param->isPromoted()) {
                    ++$propertiesTotal;
                    if ($param->type !== null) {
                        ++$propertiesTyped;
                    }
                } else {
                    ++$paramsTotal;
                    if ($param->type !== null) {
                        ++$paramsTyped;
                    }
                }
            }

            if ($functionLike instanceof ClassMethod && in_array(strtolower($functionLike->name->toString()), self::RETURNLESS_METHODS, true)) {
                continue;
            }

            ++$returnsTotal;
            if ($functionLike->getReturnType() !== null) {
                ++$returnsTyped;
            }
        }

        return TypeCoverageMetrics::fromBuckets(
            params: new TypeBucket($paramsTyped, $paramsTotal),
            returns: new TypeBucket($returnsTyped, $returnsTotal),
            properties: new TypeBucket($propertiesTyped, $propertiesTotal),
            constants: new TypeBucket($constantsTyped, $constantsTotal),
        );
    }
}
