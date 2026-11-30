<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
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
}
