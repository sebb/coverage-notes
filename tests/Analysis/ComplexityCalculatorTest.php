<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;

final class ComplexityCalculatorTest extends TestCase
{
    private CyclomaticComplexityCalculator $cyclomatic;
    private CognitiveComplexityCalculator $cognitive;

    protected function setUp(): void
    {
        $this->cyclomatic = new CyclomaticComplexityCalculator();
        $this->cognitive = new CognitiveComplexityCalculator();
    }

    public function testSimpleLinearMethod(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function add(int $a, int $b): int
            {
                return $a + $b;
            }
        }
        PHP);

        self::assertSame(1, $cyc);
        self::assertSame(0, $cog);
    }

    public function testFlatSwitchAndMatchContrastCyclomaticAndCognitive(): void
    {
        [$switchCyc, $switchCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mapSwitch(int $x): int
            {
                switch ($x) {
                    case 1: return 10;
                    case 2: return 20;
                    case 3: return 30;
                    case 4: return 40;
                    default: return 0;
                }
            }
        }
        PHP);

        self::assertSame(5, $switchCyc);
        self::assertSame(1, $switchCog);

        [$matchCyc, $matchCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mapMatch(int $x): int
            {
                return match ($x) {
                    1 => 10,
                    2 => 20,
                    3 => 30,
                    4 => 40,
                    default => 0,
                };
            }
        }
        PHP);

        self::assertSame(5, $matchCyc);
        self::assertSame(1, $matchCog);
    }

    public function testNestedLoopsAndTryCatch(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function process(array $items, bool $flag): int
            {
                try {
                    foreach ($items as $item) {
                        if ($item > 0) {
                            return $item;
                        }
                    }
                } catch (\Throwable $e) {
                    if ($flag) {
                        return -1;
                    }
                }

                return 0;
            }
        }
        PHP);

        self::assertSame(5, $cyc);
        self::assertSame(6, $cog);
    }

    public function testHybridElseIfAndElseIfFlattening(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function branch(bool $a, bool $b, bool $c): int
            {
                if ($a) {
                    return 1;
                } elseif ($b) {
                    return 2;
                } else {
                    if ($c) {
                        return 3;
                    } else {
                        return 4;
                    }
                }
            }
        }
        PHP);

        self::assertSame(4, $cyc);
        self::assertSame(4, $cog);
    }

    public function testBooleanOperatorSequences(): void
    {
        [$cycSame, $cogSame] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function sameOps(bool $a, bool $b, bool $c): bool
            {
                return $a && $b && $c;
            }
        }
        PHP);

        self::assertSame(3, $cycSame);
        self::assertSame(1, $cogSame);

        [$cycMixed, $cogMixed] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mixedOps(bool $a, bool $b, bool $c, bool $d): bool
            {
                return $a && $b || $c && $d;
            }
        }
        PHP);

        self::assertSame(4, $cycMixed);
        self::assertSame(3, $cogMixed);
    }

    public function testClosuresAndArrowFunctionsIncreaseNesting(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function callbacks(): void
            {
                $fn = function (int $x): int {
                    if ($x > 0) {
                        return $x;
                    }
                    return 0;
                };
                $arrow = fn (int $y): int => $y > 0 ? 1 : 0;
            }
        }
        PHP);

        self::assertSame(3, $cyc);
        self::assertSame(4, $cog);
    }

    public function testMultilevelJumpsGotoAndDirectRecursion(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function recurse(int $n): int
            {
                for ($i = 0; $i < 3; ++$i) {
                    for ($j = 0; $j < 3; ++$j) {
                        if ($i === $j) {
                            continue 2;
                        }
                        if ($j > 5) {
                            break 2;
                        }
                    }
                }

                if ($n > 0) {
                    return $this->recurse($n - 1);
                }

                goto done;
                done:
                return 0;
            }
        }
        PHP);

        self::assertSame(6, $cyc);
        self::assertSame(14, $cog);
    }

    public function testStandaloneFunctionRecursion(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function fact(int $n): int
        {
            return $n <= 1 ? 1 : $n * fact($n - 1);
        }
        PHP);
        self::assertNotNull($ast);

        $fn = (new NodeFinder())->findFirstInstanceOf($ast, Function_::class);
        self::assertInstanceOf(Function_::class, $fn);

        self::assertSame(2, $this->cyclomatic->calculateMethod($fn->stmts));
        self::assertSame(2, $this->cognitive->calculateMethod($fn->stmts, $fn->name->toString(), isMethod: false));
    }

    public function testWhileDoWhileAnonymousClassAndStaticRecursion(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public static function walk(int $n): int
            {
                while ($n > 10) {
                    --$n;
                }

                do {
                    ++$n;
                } while ($n < 0);

                $helper = new class {
                    public function check(bool $flag): int
                    {
                        if ($flag) {
                            return 1;
                        }

                        return 0;
                    }
                };

                if ($n > 1) {
                    return self::walk($n - 1);
                }

                return $helper->check(true);
            }
        }
        PHP);

        self::assertSame(5, $cyc);
        self::assertSame(6, $cog);
    }

    /**
     * @return array{int, int}
     */
    private function measureMethod(string $code): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        self::assertNotNull($ast);

        $method = (new NodeFinder())->findFirstInstanceOf($ast, ClassMethod::class);
        self::assertInstanceOf(ClassMethod::class, $method);
        self::assertNotNull($method->stmts);

        return [
            $this->cyclomatic->calculateMethod($method->stmts),
            $this->cognitive->calculateMethod($method->stmts, $method->name->toString(), isMethod: true),
        ];
    }
}
