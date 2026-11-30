<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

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

        $counts = (new TypeCoverageCalculator())->calculateFile($ast);

        // Params: ctorTypedParam (T), ctorUntypedParam (U), $a (T), $b (T), $c (U), $x in missingReturn (U), $x in standalone (T), $y in standalone (U) -> 4/8
        self::assertSame(['typed' => 4, 'total' => 8], $counts['params']);
        // Returns: doWork (T), missingReturn (U), standalone (T); __construct/__destruct/__clone excluded -> 2/3
        self::assertSame(['typed' => 2, 'total' => 3], $counts['returns']);
        // Properties: $typedProp (T), $untypedPropA (U), $untypedPropB (U), $promotedTyped (T), $promotedUntyped (U) -> 2/5
        self::assertSame(['typed' => 2, 'total' => 5], $counts['properties']);
        // Constants: TYPED_CONST (T), UNTYPED_CONST (U) -> 1/2
        self::assertSame(['typed' => 1, 'total' => 2], $counts['constants']);
    }
}
