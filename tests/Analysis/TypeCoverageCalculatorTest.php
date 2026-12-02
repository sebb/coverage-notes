<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;

final class TypeCoverageCalculatorTest extends TestCase
{
    public function testCountsParamsReturnsPropertiesPromotedPropertiesAndConstants(): void
    {
        $code = <<<'PHP'
        <?php

        class Example
        {
            public const int TYPED_CONST = 1;
            public const UNTYPED_CONST = 2;

            public string $typedProp = '';
            public $untypedPropA, $untypedPropB;

            public function __construct(
                public readonly int $promotedTyped,
                private $promotedUntyped,
                string $ctorTypedParam,
                $ctorUntypedParam,
            ) {
            }

            public function __destruct()
            {
            }

            public function __clone()
            {
            }

            public function doWork(int|string $a, mixed $b, $c): ?bool
            {
                $cb = static fn ($x) => $x;

                return $a !== $b && $c !== null ? true : null;
            }

            public function missingReturn($x)
            {
                return $x;
            }
        }

        function standalone(int $x, $y): void
        {
        }
        PHP;

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        self::assertNotNull($ast);

        $metrics = (new TypeCoverageCalculator(new NodeFinder()))->calculateFile($ast);

        // Params: ctorTypedParam (T), ctorUntypedParam (U), $a (T), $b (T, mixed), $c (U), $x in arrow (U), $x in missingReturn (U), $x in standalone (T), $y in standalone (U) -> 4/9
        self::assertSame(4, $metrics->params->typed);
        self::assertSame(9, $metrics->params->total);
        self::assertSame(1, $metrics->params->mixed);
        // Returns: doWork (T), arrow (U), missingReturn (U), standalone (T); __construct/__destruct/__clone excluded -> 2/4
        self::assertSame(2, $metrics->returns->typed);
        self::assertSame(4, $metrics->returns->total);
        self::assertSame(0, $metrics->returns->mixed);
        // Properties: $typedProp (T), $untypedPropA (U), $untypedPropB (U), $promotedTyped (T), $promotedUntyped (U) -> 2/5
        self::assertSame(2, $metrics->properties->typed);
        self::assertSame(5, $metrics->properties->total);
        self::assertSame(0, $metrics->properties->mixed);
        // Constants: TYPED_CONST (T), UNTYPED_CONST (U) -> 1/2
        self::assertSame(1, $metrics->constants->typed);
        self::assertSame(2, $metrics->constants->total);
        self::assertSame(0, $metrics->constants->mixed);
        self::assertSame(9, $metrics->typed);
        self::assertSame(20, $metrics->total);
        self::assertSame(1, $metrics->mixed);
    }

    public function testCountsMixedDeclarationsAcrossAllDeclarationForms(): void
    {
        $code = <<<'PHP'
        <?php

        class MixedHeavy
        {
            public const mixed CONST_A = 1, CONST_B = 2;
            public const int CONST_INT = 3;

            public mixed $propA = null, $propB = null;
            public string $propStr = '';

            public function __construct(
                public MIXED $promotedMixed,
                private int $promotedInt,
                Mixed $ctorMixedParam,
            ) {
            }

            public function handle(mixed $a, int $b): mixed
            {
                $closure = static fn (mixed $x): MIXED => $x;

                return $closure($a ?? $b);
            }
        }
        PHP;

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        self::assertNotNull($ast);

        $metrics = (new TypeCoverageCalculator(new NodeFinder()))->calculateFile($ast);

        // Params: $ctorMixedParam (M), $a (M), $b (int), $x (M) -> 4/4 typed, 3 mixed
        self::assertSame(4, $metrics->params->typed);
        self::assertSame(4, $metrics->params->total);
        self::assertSame(3, $metrics->params->mixed);
        // Returns: handle(): mixed (M), closure(): MIXED (M) -> 2/2 typed, 2 mixed
        self::assertSame(2, $metrics->returns->typed);
        self::assertSame(2, $metrics->returns->total);
        self::assertSame(2, $metrics->returns->mixed);
        // Properties: $propA (M), $propB (M), $propStr (string), $promotedMixed (M), $promotedInt (int) -> 5/5 typed, 3 mixed
        self::assertSame(5, $metrics->properties->typed);
        self::assertSame(5, $metrics->properties->total);
        self::assertSame(3, $metrics->properties->mixed);
        // Constants: CONST_A (M), CONST_B (M), CONST_INT (int) -> 3/3 typed, 2 mixed
        self::assertSame(3, $metrics->constants->typed);
        self::assertSame(3, $metrics->constants->total);
        self::assertSame(2, $metrics->constants->mixed);

        self::assertSame(14, $metrics->typed);
        self::assertSame(14, $metrics->total);
        self::assertSame(10, $metrics->mixed);
        self::assertSame(100.0, $metrics->percentage);
    }

    public function testCountsClosuresArrowFunctionsNullableIntersectionVoidAndNever(): void
    {
        $code = <<<'PHP'
        <?php

        final class Advanced
        {
            public function handle(
                ?int $nullable,
                int|string $union,
                \Countable&\Iterator $intersection,
            ): void {
                $closure = static function (string $typed, $untyped): int {
                    return strlen($typed) + (int) $untyped;
                };
                $typedArrow = fn (int $n): ?string => $n > 0 ? 'ok' : null;
                $closure('a', 1);
                $typedArrow(1);
            }

            public function abort(): never
            {
                throw new \RuntimeException('abort');
            }
        }
        PHP;

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        self::assertNotNull($ast);

        $metrics = (new TypeCoverageCalculator(new NodeFinder()))->calculateFile($ast);

        // Params: $nullable (T), $union (T), $intersection (T), $typed (T), $untyped (U), $n (T) -> 5/6
        self::assertSame(5, $metrics->params->typed);
        self::assertSame(6, $metrics->params->total);
        // Returns: handle(): void (T), closure(): int (T), arrow(): ?string (T), abort(): never (T) -> 4/4
        self::assertSame(4, $metrics->returns->typed);
        self::assertSame(4, $metrics->returns->total);
        self::assertSame(9, $metrics->typed);
        self::assertSame(10, $metrics->total);
        self::assertSame(0, $metrics->mixed);
        self::assertSame(90.0, $metrics->percentage);
    }
}
