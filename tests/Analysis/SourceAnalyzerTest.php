<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use InvalidArgumentException;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;
use Symfony\Component\Process\Process;

final class SourceAnalyzerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-analyzer-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Service', 0777, true);
        mkdir($this->tempDir . '/vendor/pkg', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    public function testAnalyzesMixedTypeCountsOnProjectAndItems(): void
    {
        file_put_contents($this->tempDir . '/src/Service/MixedSample.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Service;

        final class MixedSample
        {
            public mixed $prop = null;

            public function run(mixed $input): mixed
            {
                return $input;
            }
        }
        PHP);

        $analyzer = $this->createAnalyzer();
        $result = $analyzer->analyze(['src/Service/MixedSample.php'], $this->tempDir);
        self::assertSame(3, $result->types->project->mixed);
        self::assertSame(3, $result->types->items['App\Service\MixedSample']->mixed);
    }

    private function createAnalyzer(?Parser $parser = null): SourceAnalyzer
    {
        $nodeFinder = new NodeFinder();

        return new SourceAnalyzer(
            new CyclomaticComplexityCalculator(),
            new CognitiveComplexityCalculator(),
            new TypeCoverageCalculator($nodeFinder),
            $nodeFinder,
            $parser ?? (new ParserFactory())->createForNewestSupportedVersion(),
        );
    }

    public function testAnalyzesDirectoriesFilesExcludesVendorAndCountsHotspots(): void
    {
        // Single-class file -> keyed by FQCN
        file_put_contents($this->tempDir . '/src/Service/OrderService.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Service;

        // Comment-only line should not count toward NCLOC
        final class OrderService
        {
            public function simple(int $x): int
            {
                return $x + 1;
            }

            public function hotspot(array $a, bool $b, bool $c, bool $d, bool $e): int
            {
                if ($a !== []) {                      // +1 (0)
                    foreach ($a as $item) {           // +2 (1)
                        if ($b && $c || $d && $e) {   // +3 (2) + 3 boolean seqs = +6
                            if ($item > 0) {          // +4 (3)
                                for ($i = 0; $i < $item; ++$i) { // +5 (4)
                                    if ($i % 2 === 0) { // +6 (5)
                                        return $i;
                                    }
                                }
                            }
                        }
                    }
                }

                return 0;
            }
        }
        PHP);

        // Procedural file -> keyed by relative path
        file_put_contents($this->tempDir . '/src/helpers.php', <<<'PHP'
        <?php

        function helper($value): int
        {
            return $value ? 1 : 0;
        }
        PHP);

        // Vendor file -> excluded when scanning src/ or root
        file_put_contents($this->tempDir . '/vendor/pkg/Ignored.php', <<<'PHP'
        <?php
        class Ignored { public function f() { if (true) { if (false) {} } } }
        PHP);

        $analyzer = $this->createAnalyzer();
        $result = $analyzer->analyze(['src'], $this->tempDir);

        self::assertSame(0, $result->types->project->mixed);
        self::assertSame(0, $result->types->items['App\Service\OrderService']->mixed);
        self::assertSame(0, $result->types->items['src/helpers.php']->mixed);

        $complexity = $result->complexity;
        self::assertSame(2, $complexity->project->files);
        self::assertSame(1, $complexity->project->classes);
        self::assertSame(3, $complexity->project->methods);
        self::assertGreaterThan(15, $complexity->project->cognitive->max);
        self::assertSame(1, $complexity->project->cognitive->hotspots);

        self::assertArrayHasKey('App\Service\OrderService', $complexity->items);
        self::assertArrayHasKey('src/helpers.php', $complexity->items);
        self::assertArrayNotHasKey('Ignored', $complexity->items);

        $orderComplexity = $complexity->items['App\Service\OrderService'];
        self::assertSame(2, $orderComplexity->methods);
        self::assertSame(1, $orderComplexity->cognitive->hotspots);
        self::assertSame(24, $orderComplexity->cognitive->max);
        self::assertSame(24, $orderComplexity->cognitive->total);

        $types = $result->types;
        self::assertArrayHasKey('App\Service\OrderService', $types->items);
        self::assertArrayHasKey('src/helpers.php', $types->items);
        self::assertSame(100.0, $types->items['App\Service\OrderService']->percentage);
        self::assertSame(50.0, $types->items['src/helpers.php']->percentage);
        self::assertSame(7, $types->project->params->total);
        self::assertSame(6, $types->project->params->typed);
        self::assertSame(3, $types->project->returns->total);
        self::assertSame(3, $types->project->returns->typed);

        // Also works when given a single file path directly
        $singleResult = $analyzer->analyze([$this->tempDir . '/src/helpers.php'], $this->tempDir);
        self::assertCount(1, $singleResult->complexity->items);
        self::assertArrayHasKey('src/helpers.php', $singleResult->complexity->items);
    }

    public function testThrowsWhenSourcePathDoesNotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');
        $this->createAnalyzer()->analyze(['nonexistent-dir'], $this->tempDir);
    }

    public function testThrowsWhenSourcePathsEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one source path must be provided.');
        $this->createAnalyzer()->analyze([], $this->tempDir);
    }

    public function testHandlesAbstractMethodsFunctionHotspotsAndNullWorkspaceRoot(): void
    {
        file_put_contents($this->tempDir . '/src/Contract.php', <<<'PHP'
        <?php

        namespace App;

        abstract class Contract
        {
            abstract public function run(int $x): int;

            public function concretely(int $x): int
            {
                return $x;
            }
        }
        PHP);

        file_put_contents($this->tempDir . '/src/fn_hotspot.php', <<<'PHP'
        <?php

        function complexHelper(array $items, bool $a, bool $b, bool $c, bool $d): int
        {
            if ($items !== []) {
                foreach ($items as $item) {
                    if ($a && $b || $c && $d) {
                        if ($item > 0) {
                            for ($i = 0; $i < $item; ++$i) {
                                if ($i % 2 === 0) {
                                    return $i;
                                }
                            }
                        }
                    }
                }
            }

            return 0;
        }
        PHP);

        $analyzer = $this->createAnalyzer();

        // Non-canonical workspace root exercises realpath prefix resolution
        $nonCanonicalRoot = $this->tempDir . '/src/..';
        $relativeResult = $analyzer->analyze(['src'], $nonCanonicalRoot);
        self::assertArrayHasKey('src/fn_hotspot.php', $relativeResult->complexity->items);
        self::assertSame(1, $relativeResult->complexity->project->cognitive->hotspots);
        self::assertSame(1, $relativeResult->complexity->items['App\Contract']->methods);

        // Null workspace root exercises full path fallback
        $absFile = str_replace('\\', '/', realpath($this->tempDir . '/src/fn_hotspot.php') ?: $this->tempDir . '/src/fn_hotspot.php');
        $noRootResult = $analyzer->analyze([$absFile]);
        self::assertArrayHasKey($absFile, $noRootResult->complexity->items);
    }

    public function testThrowsWhenParserReturnsNull(): void
    {
        $file = $this->tempDir . '/src/Sample.php';
        file_put_contents($file, "<?php\necho 1;\n");

        $parser = $this->createStub(Parser::class);
        $parser->method('parse')->willReturn(null);

        $analyzer = $this->createAnalyzer($parser);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to parse PHP file');
        $analyzer->analyze([$file]);
    }

    public function testAvoidsDoubleCountingNestedFunctionsAndAnonymousClassesAndCountsMultiLineStringsInNcloc(): void
    {
        file_put_contents($this->tempDir . '/src/Multi.php', <<<'PHP'
        <?php

        namespace App;

        class FirstClass
        {
            public function outer(bool $a): string
            {
                function inner(bool $b): int
                {
                    if ($b) {
                        return 1;
                    }

                    return 0;
                }

                $anon = new class {
                    public function check(bool $c): int
                    {
                        return $c ? 1 : 0;
                    }
                };

                $doc = <<<TXT
                line1
                line2
                line3
                TXT;

                return $a ? $doc : (string) (inner($a) + $anon->check($a));
            }
        }

        class SecondClass
        {
        }
        PHP);

        $result = $this->createAnalyzer()->analyze(['src/Multi.php'], $this->tempDir);

        // Multiple classes in one file fall back to relative file path
        self::assertArrayHasKey('src/Multi.php', $result->complexity->items);
        $item = $result->complexity->items['src/Multi.php'];

        // 3 methods (outer + check + inner), none double-counted:
        // outer: cyc 2, cog 1 | check: cyc 2, cog 1 | inner: cyc 2, cog 1 -> total cyc 6, total cog 3
        self::assertSame(3, $item->methods);
        self::assertSame(6, $item->cyclomatic->total);
        self::assertSame(3, $item->cognitive->total);

        // Compare against heredoc-only file vs single-line string to verify multi-line token NCLOC
        file_put_contents($this->tempDir . '/src/OneLine.php', "<?php\n\$x = 'abc';\n");
        file_put_contents($this->tempDir . '/src/MultiLineStr.php', "<?php\n\$x = <<<TXT\na\nb\nc\nTXT;\n");

        $oneLine = $this->createAnalyzer()->analyze(['src/OneLine.php'], $this->tempDir)->complexity->project->ncloc;
        $multiLine = $this->createAnalyzer()->analyze(['src/MultiLineStr.php'], $this->tempDir)->complexity->project->ncloc;
        self::assertSame(1, $oneLine);
        self::assertSame(5, $multiLine);
    }

    public function testCollectsExactDeclarationLinesAndEnforcesStrictCognitiveThresholdBoundary(): void
    {
        // Class starts at line 9; boundary15 has cognitive complexity 15 (not a hotspot),
        // above16 has cognitive complexity 16 (hotspot at line 27).
        file_put_contents($this->tempDir . '/src/BoundaryClass.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

// Leading comment before class declaration

final class BoundaryClass
{
    public function boundary15(bool $a, bool $b, bool $c, bool $d, bool $e): int
    {
        if ($a) {
            if ($b) {
                if ($c) {
                    if ($d) {
                        if ($e) {
                            return 1;
                        }
                    }
                }
            }
        }

        return 0;
    }

    public function above16(bool $a, bool $b, bool $c, bool $d, bool $e, bool $f): int
    {
        if ($a) {
            if ($b) {
                if ($c) {
                    if ($d) {
                        if ($e) {
                            return 1;
                        }
                    }
                }
            }
        }
        if ($f) {
            return 2;
        }

        return 0;
    }
}
PHP);

        // Procedural function hotspot at line 5
        file_put_contents($this->tempDir . '/src/procedural_hotspot.php', <<<'PHP'
<?php

declare(strict_types=1);

function proceduralAbove15(bool $a, bool $b, bool $c, bool $d, bool $e, bool $f): int
{
    if ($a) {
        if ($b) {
            if ($c) {
                if ($d) {
                    if ($e) {
                        return 1;
                    }
                }
            }
        }
    }
    if ($f) {
        return 2;
    }

    return 0;
}
PHP);

        $result = $this->createAnalyzer()->analyze(['src/BoundaryClass.php', 'src/procedural_hotspot.php'], $this->tempDir);

        self::assertArrayHasKey('App\BoundaryClass', $result->metadata->itemLocations);
        self::assertSame('src/BoundaryClass.php', $result->metadata->itemLocations['App\BoundaryClass']->path);
        self::assertSame(9, $result->metadata->itemLocations['App\BoundaryClass']->line);

        self::assertSame(1, $result->complexity->items['App\BoundaryClass']->cognitive->hotspots);
        self::assertCount(2, $result->metadata->cognitiveHotspots);

        $hotspotsByMethod = [];
        foreach ($result->metadata->cognitiveHotspots as $hotspot) {
            $hotspotsByMethod[$hotspot->methodName] = $hotspot;
        }

        self::assertArrayNotHasKey('boundary15', $hotspotsByMethod);
        self::assertArrayHasKey('above16', $hotspotsByMethod);
        self::assertSame('src/BoundaryClass.php', $hotspotsByMethod['above16']->path);
        self::assertSame(28, $hotspotsByMethod['above16']->line);
        self::assertSame(16.0, $hotspotsByMethod['above16']->value);

        self::assertArrayHasKey('proceduralAbove15', $hotspotsByMethod);
        self::assertSame('src/procedural_hotspot.php', $hotspotsByMethod['proceduralAbove15']->path);
        self::assertSame(5, $hotspotsByMethod['proceduralAbove15']->line);
        self::assertSame(16.0, $hotspotsByMethod['proceduralAbove15']->value);
    }
}
