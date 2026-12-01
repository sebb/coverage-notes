<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use InvalidArgumentException;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Symfony\Component\Process\Process;

final class SnapshotAssemblerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-assembler-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    private function createAssembler(): SnapshotAssembler
    {
        $nodeFinder = new NodeFinder();

        return new SnapshotAssembler(
            new CloverParser(),
            new SourceAnalyzer(
                new CyclomaticComplexityCalculator(),
                new CognitiveComplexityCalculator(),
                new TypeCoverageCalculator($nodeFinder),
                $nodeFinder,
                (new ParserFactory())->createForNewestSupportedVersion(),
            ),
        );
    }

    public function testThrowsWhenNoMetricInputsAreProvided(): void
    {
        $assembler = $this->createAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No metric inputs provided.');

        $assembler->collect(null, [], $this->tempDir);
    }

    public function testCollectsCloverOnlySourceOnlyAndCombinedSnapshots(): void
    {
        $sourceFile = $this->tempDir . '/src/Sample.php';
        file_put_contents(
            $sourceFile,
            <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App;

            final class Sample
            {
                public function add(int $a, int $b): int
                {
                    if ($a > 0) {
                        return $a + $b;
                    }

                    return $b;
                }
            }
            PHP,
        );

        $cloverFile = $this->tempDir . '/coverage.xml';
        file_put_contents(
            $cloverFile,
            <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="{$sourceFile}">
                  <class name="App\\Sample" namespace="App">
                    <metrics complexity="2" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
                  </class>
                  <metrics loc="18" ncloc="12" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
                </file>
                <metrics files="1" loc="18" ncloc="12" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
              </project>
            </coverage>
            XML,
        );

        $assembler = $this->createAssembler();

        $cloverOnly = $assembler->collect($cloverFile, [], $this->tempDir);
        self::assertNotNull($cloverOnly->coverage);
        self::assertNull($cloverOnly->complexity);
        self::assertNull($cloverOnly->types);
        self::assertSame(100.0, $cloverOnly->coverage->project->percentage);

        $sourceOnly = $assembler->collect(null, ['src'], $this->tempDir);
        self::assertNull($sourceOnly->coverage);
        self::assertNotNull($sourceOnly->complexity);
        self::assertNotNull($sourceOnly->types);
        self::assertSame(1, $sourceOnly->complexity->project->cognitive->max);
        self::assertSame(100.0, $sourceOnly->types->project->percentage);

        $combined = $assembler->collect($cloverFile, ['src'], $this->tempDir);
        self::assertNotNull($combined->coverage);
        self::assertNotNull($combined->complexity);
        self::assertNotNull($combined->types);
    }

    public function testStripsSeparateCloverRootWithoutAffectingWorkspaceForSource(): void
    {
        file_put_contents($this->tempDir . '/src/helpers.php', "<?php\nfunction helper(): int { return 1; }\n");

        $cloverFile = $this->tempDir . '/foreign-coverage.xml';
        file_put_contents(
            $cloverFile,
            <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="/app/src/helpers.php">
                  <line num="2" type="method" name="helper" complexity="1" crap="1.0" count="1"/>
                  <metrics statements="1" coveredstatements="1"/>
                </file>
                <metrics statements="1" coveredstatements="1"/>
              </project>
            </coverage>
            XML,
        );

        $snapshot = $this->createAssembler()->collect($cloverFile, ['src'], $this->tempDir, '/app');

        self::assertNotNull($snapshot->coverage);
        self::assertArrayHasKey('src/helpers.php', $snapshot->coverage->items);
        self::assertNotNull($snapshot->complexity);
        self::assertArrayHasKey('src/helpers.php', $snapshot->complexity->items);
        self::assertSame('src/helpers.php', $snapshot->metadata->itemLocations['src/helpers.php']->path ?? null);
    }

    public function testThrowsWhenCloverRootIsNotAbsolute(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');

        $this->createAssembler()->collect(null, ['src'], $this->tempDir, 'app');
    }

    public function testThrowsWhenCloverRootHasLeadingWhitespace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');

        $this->createAssembler()->collect(null, ['src'], $this->tempDir, ' /app');
    }
}
