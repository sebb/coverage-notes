<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Coverage;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;

final class CloverParserTest extends TestCase
{
    public function testParsesClassesAndProceduralFilesAndRoundTripsJson(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/Service/PaymentService.php">
              <class name="App\Service\PaymentService" namespace="App\Service">
                <metrics complexity="5" methods="3" coveredmethods="2" statements="40" coveredstatements="36"/>
              </class>
              <line num="10" type="method" name="charge" complexity="2" crap="2.0" count="5"/>
              <line num="20" type="method" name="refund" complexity="6" crap="42.0" count="0"/>
              <metrics loc="100" ncloc="80" classes="1" methods="3" coveredmethods="2" statements="40" coveredstatements="36"/>
            </file>
            <file name="/app/src/Contract/GatewayInterface.php">
              <metrics loc="20" ncloc="15" classes="0" methods="0" coveredmethods="0" statements="0" coveredstatements="0"/>
            </file>
            <file name="/app/src/helpers.php">
              <line num="5" type="method" name="helper" complexity="3" crap="12.5" count="1"/>
              <metrics loc="30" ncloc="25" classes="0" methods="0" coveredmethods="0" statements="10" coveredstatements="6"/>
            </file>
            <metrics files="3" loc="150" ncloc="120" classes="1" methods="3" coveredmethods="2" statements="50" coveredstatements="42"/>
          </project>
        </coverage>
        XML;

        $parser = new CloverParser();
        $summary = $parser->parseXml($xml, '/app');

        self::assertSame(50, $summary->project->statements);
        self::assertSame(42, $summary->project->covered);
        self::assertSame(84.0, $summary->project->percentage);
        self::assertSame(42.0, $summary->project->maxCrap);
        self::assertSame(1, $summary->project->crapHotspots);

        self::assertCount(2, $summary->items);
        self::assertArrayHasKey('App\Service\PaymentService', $summary->items);
        self::assertArrayHasKey('src/helpers.php', $summary->items);

        self::assertSame(90.0, $summary->items['App\Service\PaymentService']->percentage);
        self::assertSame(42.0, $summary->items['App\Service\PaymentService']->maxCrap);
        self::assertSame(1, $summary->items['App\Service\PaymentService']->crapHotspots);
        self::assertSame(60.0, $summary->items['src/helpers.php']->percentage);
        self::assertSame(12.5, $summary->items['src/helpers.php']->maxCrap);
        self::assertSame(0, $summary->items['src/helpers.php']->crapHotspots);

        $snapshot = new QualitySnapshot(coverage: $summary);
        $serializer = QualitySerializer::createDefault();
        $json = $serializer->serializeSnapshot($snapshot);
        self::assertStringContainsString('"version": 1', $json);
        self::assertStringContainsString('"coverage": {', $json);
        self::assertStringContainsString('"App\\\\Service\\\\PaymentService": {', $json);
        self::assertStringContainsString('"src/helpers.php": {', $json);

        self::assertStringNotContainsString('"metadata"', $json);

        $rehydrated = $serializer->deserializeSnapshot($json);
        self::assertNotNull($rehydrated->coverage);
        self::assertEquals($summary->project, $rehydrated->coverage->project);
        self::assertEquals($summary->items, $rehydrated->coverage->items);
    }

    public function testParseFileReadsDiskAndThrowsForMissingFile(): void
    {
        $tempFile = sys_get_temp_dir() . '/clover-parser-test-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($tempFile, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/outside/path/script.php">
              <metrics statements="20" coveredstatements="15"/>
            </file>
            <file name="/app/src/NoMetrics.php"/>
            <file name="/app/src/DuplicateA.php">
              <class name="\App\SharedClass">
                <metrics statements="5" coveredstatements="2"/>
              </class>
              <line num="1" type="method" name="a" crap="31.5" count="0"/>
              <metrics statements="5" coveredstatements="2"/>
            </file>
            <file name="/app/src/DuplicateB.php">
              <class name="App\SharedClass">
                <metrics statements="15" coveredstatements="13"/>
              </class>
              <line num="1" type="method" name="b" crap="40.25" count="0"/>
              <metrics statements="15" coveredstatements="13"/>
            </file>
            <metrics statements="40" coveredstatements="30"/>
          </project>
        </coverage>
        XML);

        try {
            $parser = new CloverParser();
            $summary = $parser->parseFile($tempFile, '/app');

            self::assertSame(75.0, $summary->project->percentage);
            self::assertSame(40.25, $summary->project->maxCrap);
            self::assertSame(2, $summary->project->crapHotspots);
            self::assertCount(2, $summary->items);
            self::assertArrayHasKey('/outside/path/script.php', $summary->items);
            self::assertNull($summary->items['/outside/path/script.php']->maxCrap);
            self::assertNull($summary->items['/outside/path/script.php']->crapHotspots);
            self::assertSame(20, $summary->items['App\SharedClass']->statements);
            self::assertSame(15, $summary->items['App\SharedClass']->covered);
            self::assertSame(75.0, $summary->items['App\SharedClass']->percentage);
            self::assertSame(40.25, $summary->items['App\SharedClass']->maxCrap);
            self::assertSame(2, $summary->items['App\SharedClass']->crapHotspots);
        } finally {
            @unlink($tempFile);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist or is not readable');
        (new CloverParser())->parseFile('/non-existent/coverage.xml');
    }

    public function testThrowsOnInvalidXml(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Clover XML content.');
        (new CloverParser())->parseXml('<not-valid-xml');
    }

    public function testThrowsWhenProjectMetricsMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Clover XML is missing <project><metrics> element.');
        (new CloverParser())->parseXml('<coverage><project/></coverage>');
    }

    public function testCalculatePercentageReturns100WhenNoStatements(): void
    {
        self::assertSame(100.0, ItemMetrics::calculatePercentage(0, 0));
    }

    public function testParsesWithoutWorkspaceRootAndMergesFilesWithoutCrapMetrics(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/repo/src/A.php">
              <class name="App\Merged">
                <metrics statements="5" coveredstatements="4"/>
              </class>
              <line num="5" type="method" name="m1" crap="" count="1"/>
              <line num="6" type="stmt" count="1"/>
              <metrics statements="5" coveredstatements="4"/>
            </file>
            <file name="/repo/src/B.php">
              <class name="App\Merged">
                <metrics statements="5" coveredstatements="5"/>
              </class>
              <line num="10" type="stmt" count="1"/>
              <metrics statements="5" coveredstatements="5"/>
            </file>
            <metrics statements="10" coveredstatements="9"/>
          </project>
        </coverage>
        XML;

        $summary = (new CloverParser())->parseXml($xml);
        self::assertArrayHasKey('App\Merged', $summary->items);
        self::assertSame(10, $summary->items['App\Merged']->statements);
        self::assertSame(9, $summary->items['App\Merged']->covered);
        self::assertNull($summary->items['App\Merged']->maxCrap);
        self::assertNull($summary->items['App\Merged']->crapHotspots);
    }

    public function testCanonicalizesNonCanonicalWorkspaceRootLikeSourceAnalyzer(): void
    {
        $tempDir = sys_get_temp_dir() . '/clover-canonical-' . bin2hex(random_bytes(4));
        mkdir($tempDir . '/src', 0777, true);

        try {
            $realDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $xml = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="{$realDir}/src/helpers.php">
                  <metrics statements="10" coveredstatements="8"/>
                </file>
                <metrics statements="10" coveredstatements="8"/>
              </project>
            </coverage>
            XML;

            $summary = (new CloverParser())->parseXml($xml, $tempDir . '/src/..');
            self::assertArrayHasKey('src/helpers.php', $summary->items);
            self::assertSame(80.0, $summary->items['src/helpers.php']->percentage);
        } finally {
            @rmdir($tempDir . '/src');
            @rmdir($tempDir);
        }
    }

    public function testItemMetricsAddCombinesStatementsAndNullableCrapMetrics(): void
    {
        $noCrapA = new ItemMetrics(statements: 10, covered: 8);
        $noCrapB = new ItemMetrics(statements: 10, covered: 7);
        $crapLow = new ItemMetrics(statements: 10, covered: 9, maxCrap: 12.5, crapHotspots: 0);
        $crapHigh = new ItemMetrics(statements: 10, covered: 5, maxCrap: 42.0, crapHotspots: 2);

        $bothNull = $noCrapA->add($noCrapB);
        self::assertSame(20, $bothNull->statements);
        self::assertSame(15, $bothNull->covered);
        self::assertSame(75.0, $bothNull->percentage);
        self::assertNull($bothNull->maxCrap);
        self::assertNull($bothNull->crapHotspots);

        $leftNull = $noCrapA->add($crapLow);
        self::assertSame(12.5, $leftNull->maxCrap);
        self::assertSame(0, $leftNull->crapHotspots);

        $rightNull = $crapLow->add($noCrapB);
        self::assertSame(12.5, $rightNull->maxCrap);
        self::assertSame(0, $rightNull->crapHotspots);

        $bothNonNull = $crapLow->add($crapHigh);
        self::assertSame(20, $bothNonNull->statements);
        self::assertSame(14, $bothNonNull->covered);
        self::assertSame(70.0, $bothNonNull->percentage);
        self::assertSame(42.0, $bothNonNull->maxCrap);
        self::assertSame(2, $bothNonNull->crapHotspots);
    }

    public function testCollectsExactCrapHotspotLinesAndEnforcesStrictCrapThresholdBoundary(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/BoundaryCrap.php">
              <class name="App\BoundaryCrap" namespace="App">
                <metrics statements="20" coveredstatements="10"/>
              </class>
              <line num="14" type="method" name="atThreshold" complexity="5" crap="30.0" count="0"/>
              <line num="29" type="method" name="justAboveThreshold" complexity="5" crap="30.01" count="0"/>
              <metrics statements="20" coveredstatements="10"/>
            </file>
            <metrics statements="20" coveredstatements="10"/>
          </project>
        </coverage>
        XML;

        $summary = (new CloverParser())->parseXml($xml, '/app');

        self::assertSame(1, $summary->items['App\BoundaryCrap']->crapHotspots);
        self::assertArrayHasKey('App\BoundaryCrap', $summary->metadata->itemLocations);
        self::assertSame('src/BoundaryCrap.php', $summary->metadata->itemLocations['App\BoundaryCrap']->path);

        self::assertCount(1, $summary->metadata->crapHotspots);
        $hotspot = $summary->metadata->crapHotspots[0];
        self::assertSame('App\BoundaryCrap', $hotspot->itemKey);
        self::assertSame('justAboveThreshold', $hotspot->methodName);
        self::assertSame('src/BoundaryCrap.php', $hotspot->path);
        self::assertSame(29, $hotspot->line);
        self::assertSame(30.01, $hotspot->value);
    }
}
