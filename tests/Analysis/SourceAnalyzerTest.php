<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use InvalidArgumentException;
use PhpParser\Parser;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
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

        $analyzer = new SourceAnalyzer();
        $result = $analyzer->analyze(['src'], $this->tempDir);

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
        (new SourceAnalyzer())->analyze(['nonexistent-dir'], $this->tempDir);
    }

    public function testThrowsWhenSourcePathsEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one source path must be provided.');
        (new SourceAnalyzer())->analyze([], $this->tempDir);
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

        $analyzer = new SourceAnalyzer();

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

        $analyzer = new SourceAnalyzer(parser: $parser);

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

        $result = (new SourceAnalyzer())->analyze(['src/Multi.php'], $this->tempDir);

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

        $oneLine = (new SourceAnalyzer())->analyze(['src/OneLine.php'], $this->tempDir)->complexity->project->ncloc;
        $multiLine = (new SourceAnalyzer())->analyze(['src/MultiLineStr.php'], $this->tempDir)->complexity->project->ncloc;
        self::assertSame(1, $oneLine);
        self::assertSame(5, $multiLine);
    }
}
