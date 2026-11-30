<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;

final readonly class TypeCoverageCalculator
{
    private const array RETURNLESS_METHODS = ['__construct', '__destruct', '__clone'];

    public function __construct(
        private NodeFinder $nodeFinder = new NodeFinder(),
    ) {
    }

    /**
     * @param array<array-key, Stmt> $stmts
     *
     * @return array{
     *     params: array{typed: int, total: int},
     *     returns: array{typed: int, total: int},
     *     properties: array{typed: int, total: int},
     *     constants: array{typed: int, total: int},
     * }
     */
    public function calculateFile(array $stmts): array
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

        foreach ($this->nodeFinder->findInstanceOf($stmts, ClassMethod::class) as $method) {
            foreach ($method->params as $param) {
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

            if (!in_array(strtolower($method->name->toString()), self::RETURNLESS_METHODS, true)) {
                ++$returnsTotal;
                if ($method->returnType !== null) {
                    ++$returnsTyped;
                }
            }
        }

        foreach ($this->nodeFinder->findInstanceOf($stmts, Function_::class) as $function) {
            foreach ($function->params as $param) {
                ++$paramsTotal;
                if ($param->type !== null) {
                    ++$paramsTyped;
                }
            }

            ++$returnsTotal;
            if ($function->returnType !== null) {
                ++$returnsTyped;
            }
        }

        return [
            'params' => ['typed' => $paramsTyped, 'total' => $paramsTotal],
            'returns' => ['typed' => $returnsTyped, 'total' => $returnsTotal],
            'properties' => ['typed' => $propertiesTyped, 'total' => $propertiesTotal],
            'constants' => ['typed' => $constantsTyped, 'total' => $constantsTotal],
        ];
    }
}
