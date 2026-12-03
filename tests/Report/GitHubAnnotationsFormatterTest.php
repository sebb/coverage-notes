<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Report;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Report\CodeQualityFindingCollector;
use Sebb\QualityNotes\Report\CodeQualitySeverity;
use Sebb\QualityNotes\Report\GitHubAnnotationsFormatter;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class GitHubAnnotationsFormatterTest extends TestCase
{
    public function testSeverityRankOrdersSeveritiesAscending(): void
    {
        self::assertSame(1, CodeQualitySeverity::Info->rank());
        self::assertSame(2, CodeQualitySeverity::Minor->rank());
        self::assertSame(3, CodeQualitySeverity::Major->rank());
        self::assertSame(4, CodeQualitySeverity::Critical->rank());
        self::assertSame(5, CodeQualitySeverity::Blocker->rank());
    }

    public function testEscapesWorkflowCommandDataAndPropertiesInSinglePass(): void
    {
        $raw = "50% drop:\r\nfirst,second";

        self::assertSame('50%25 drop:%0D%0Afirst,second', GitHubAnnotationsFormatter::escapeData($raw));
        self::assertSame('50%25 drop%3A%0D%0Afirst%2Csecond', GitHubAnnotationsFormatter::escapeProperty($raw));
    }

    public function testEmptyDiffProducesEmptyReport(): void
    {
        $report = $this->createFormatter()->format(new QualityDiff());

        self::assertSame([], $report->lines);
        self::assertSame(0, $report->skippedNonRelativePaths);
        self::assertSame(0, $report->omittedErrors);
        self::assertSame(0, $report->omittedWarnings);
    }

    public function testFormatsAllFindingTypesWithoutBaselineAndMapsCriticalToError(): void
    {
        $metadata = new SourceMetadata(
            itemLocations: [
                'App\Service\OrderService' => new ItemLocation('src/Service/OrderService.php', 12),
                'App\Service\NewService' => new ItemLocation('src/Service/NewService.php', 8),
                'App\Service\MixedService' => new ItemLocation('src/Service/MixedService.php', 15),
                'App\Service\TypeDropService' => new ItemLocation('src/Service/TypeDropService.php', 20),
            ],
            cognitiveHotspots: [
                new MethodHotspot('App\Service\OrderService', 'criticalCog', 'src/Service/OrderService.php', 45, 32.0),
                new MethodHotspot('App\Service\OrderService', 'majorCog', 'src/Service/OrderService.php', 80, 18.0),
            ],
            crapHotspots: [
                new MethodHotspot('App\Service\OrderService', 'criticalCrap', 'src/Service/OrderService.php', 46, 65.5),
                new MethodHotspot('src/helpers.php', 'majorCrap', 'src/helpers.php', 22, 35.0),
            ],
        );

        $coverageDiff = new CoverageDiff(
            current: new CoverageSummary(new ItemMetrics(100, 70, maxCrap: 65.5, crapHotspots: 2)),
            changedItems: [
                'App\Service\OrderService' => new ItemDiff('App\Service\OrderService', ItemChangeType::Modified, new ItemMetrics(50, 45), new ItemMetrics(50, 38)),
                'App\Service\NewService' => new ItemDiff('App\Service\NewService', ItemChangeType::Added, null, new ItemMetrics(20, 0)),
            ],
        );

        $complexityDiff = new ComplexityDiff(
            current: new ComplexitySummary(
                new ComplexityProjectMetrics(1, 1, 2, 50, new ComplexityDistribution(10, 5.0, 8), new ComplexityDistribution(50, 25.0, 32, 2)),
            ),
        );

        $typesDiff = new TypeCoverageDiff(
            current: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            changedItems: [
                'App\Service\TypeDropService' => new TypeCoverageItemDiff('App\Service\TypeDropService', ItemChangeType::Modified, new TypeBucket(10, 10), new TypeBucket(8, 10)),
                'App\Service\MixedService' => new TypeCoverageItemDiff('App\Service\MixedService', ItemChangeType::Modified, new TypeBucket(10, 10, mixed: 0), new TypeBucket(10, 10, mixed: 2)),
            ],
        );

        $report = $this->createFormatter()->format(new QualityDiff(
            coverage: $coverageDiff,
            complexity: $complexityDiff,
            types: $typesDiff,
            metadata: $metadata,
        ));

        self::assertSame(0, $report->omittedErrors);
        self::assertSame(0, $report->omittedWarnings);
        self::assertCount(8, $report->lines);

        // First two lines are ::error (Critical cognitive & Critical CRAP)
        self::assertStringStartsWith('::error file=src/Service/OrderService.php,line=45,title=Cognitive complexity hotspot::', $report->lines[0]);
        self::assertStringStartsWith('::error file=src/Service/OrderService.php,line=46,title=CRAP index hotspot::', $report->lines[1]);

        // Remaining 6 lines are ::warning, with % escaped as %25
        self::assertStringStartsWith('::warning file=src/Service/NewService.php,line=8,title=Low new file coverage::', $report->lines[2]);
        self::assertStringContainsString('0.00%25', $report->lines[2]);
        self::assertStringStartsWith('::warning file=src/Service/OrderService.php,line=12,title=Coverage regression::', $report->lines[3]);
        self::assertStringContainsString('14.00%25', $report->lines[3]);

        $joined = implode("\n", $report->lines);
        self::assertStringContainsString('title=Type coverage regression::', $joined);
        self::assertStringContainsString('title=Mixed type increase::', $joined);
        self::assertStringContainsString('src/helpers.php', $joined);
    }

    public function testBaselineScopingRestrictsHotspotsToChangedNonRemovedItemsAndFiles(): void
    {
        $metadata = new SourceMetadata(
            itemLocations: [
                'App\ChangedByCoverage' => new ItemLocation('src/ChangedByCoverage.php', 10),
                'App\ChangedByComplexity' => new ItemLocation('src/ChangedByComplexity.php', 10),
                'App\ChangedByTypes' => new ItemLocation('src/ChangedByTypes.php', 10),
                'App\UntouchedClass' => new ItemLocation('src/UntouchedClass.php', 10),
                'App\OutsideChanged' => new ItemLocation('/outside/Changed.php', 10),
            ],
            cognitiveHotspots: [
                new MethodHotspot('App\ChangedByCoverage', 'hotCov', 'src/ChangedByCoverage.php', 20, 20.0),
                new MethodHotspot('App\ChangedByComplexity', 'hotCplx', 'src/ChangedByComplexity.php', 25, 22.0),
                new MethodHotspot('src/ChangedByTypes.php', 'proceduralHotspotInSameFile', 'src/ChangedByTypes.php', 30, 19.0),
                new MethodHotspot('App\UntouchedClass', 'untouchedHot', 'src/UntouchedClass.php', 40, 35.0),
                new MethodHotspot('App\RemovedClass', 'removedHot', 'src/RemovedClass.php', 50, 35.0),
            ],
            crapHotspots: [
                new MethodHotspot('App\UntouchedClass', 'untouchedCrap', 'src/UntouchedClass.php', 45, 70.0),
            ],
        );

        $baselineCoverage = new CoverageSummary(new ItemMetrics(100, 90));
        $coverageDiff = new CoverageDiff(
            current: new CoverageSummary(new ItemMetrics(100, 88, maxCrap: 70.0, crapHotspots: 1)),
            baseline: $baselineCoverage,
            changedItems: [
                'App\ChangedByCoverage' => new ItemDiff('App\ChangedByCoverage', ItemChangeType::Modified, new ItemMetrics(10, 10), new ItemMetrics(10, 10)),
                'App\RemovedClass' => new ItemDiff('App\RemovedClass', ItemChangeType::Removed, new ItemMetrics(10, 10), null),
                'App\UnresolvedLocation' => new ItemDiff('App\UnresolvedLocation', ItemChangeType::Modified, new ItemMetrics(10, 10), new ItemMetrics(10, 10)),
                'App\OutsideChanged' => new ItemDiff('App\OutsideChanged', ItemChangeType::Modified, new ItemMetrics(10, 10), new ItemMetrics(10, 10)),
            ],
        );

        $complexityMetrics = new ComplexityProjectMetrics(1, 1, 1, 10, new ComplexityDistribution(5, 5.0, 5), new ComplexityDistribution(22, 22.0, 22, 1));
        $complexityDiff = new ComplexityDiff(
            current: new ComplexitySummary($complexityMetrics),
            baseline: new ComplexitySummary($complexityMetrics),
            changedItems: [
                'App\ChangedByComplexity' => new ComplexityItemDiff('App\ChangedByComplexity', ItemChangeType::Modified, new ComplexityItemMetrics(1, 10, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(20, 20.0, 20, 1)), new ComplexityItemMetrics(1, 10, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(22, 22.0, 22, 1))),
            ],
        );

        $typesDiff = new TypeCoverageDiff(
            current: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            baseline: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            changedItems: [
                'App\ChangedByTypes' => new TypeCoverageItemDiff('App\ChangedByTypes', ItemChangeType::Modified, new TypeBucket(10, 10), new TypeBucket(9, 10)),
            ],
        );

        $report = $this->createFormatter()->format(new QualityDiff(
            coverage: $coverageDiff,
            complexity: $complexityDiff,
            types: $typesDiff,
            metadata: $metadata,
        ));

        $joined = implode("\n", $report->lines);
        self::assertStringContainsString('hotCov()', $joined);
        self::assertStringContainsString('hotCplx()', $joined);
        self::assertStringContainsString('proceduralHotspotInSameFile()', $joined);
        self::assertStringContainsString('title=Type coverage regression::', $joined);
        self::assertStringNotContainsString('untouchedHot', $joined);
        self::assertStringNotContainsString('untouchedCrap', $joined);
        self::assertStringNotContainsString('removedHot', $joined);

        // Docs-only PR with baseline and empty changedItems emits zero hotspot annotations
        $docsOnlyDiff = new QualityDiff(
            coverage: new CoverageDiff(current: $baselineCoverage, baseline: $baselineCoverage, changedItems: []),
            complexity: new ComplexityDiff(current: new ComplexitySummary($complexityMetrics), baseline: new ComplexitySummary($complexityMetrics), changedItems: []),
            metadata: $metadata,
        );
        self::assertSame([], $this->createFormatter()->format($docsOnlyDiff)->lines);
    }

    public function testPrioritizesDiffRegressionsAndCapsPerLevelWithNotice(): void
    {
        $cognitiveHotspots = [];
        $itemLocations = [];
        $coverageChanged = [];

        // 12 Critical cognitive hotspots -> 12 errors (cap 10, omit 2)
        for ($i = 1; $i <= 12; ++$i) {
            $cognitiveHotspots[] = new MethodHotspot('App\Hot', sprintf('crit%02d', $i), 'src/Hot.php', 100 + $i, 35.0);
        }

        // 5 Major hotspots (warning, Hotspot)
        for ($i = 1; $i <= 5; ++$i) {
            $cognitiveHotspots[] = new MethodHotspot('App\Hot', sprintf('maj%02d', $i), 'src/Hot.php', 200 + $i, 20.0);
        }

        // 5 Major diff regressions + 5 Minor diff regressions -> total 15 warnings (cap 10, omit 5)
        for ($i = 1; $i <= 5; ++$i) {
            $majorName = sprintf('App\MajorDrop%02d', $i);
            $itemLocations[$majorName] = new ItemLocation(sprintf('src/MajorDrop%02d.php', $i), 10);
            $coverageChanged[$majorName] = new ItemDiff($majorName, ItemChangeType::Modified, new ItemMetrics(10, 10), new ItemMetrics(10, 8)); // -20% -> Major

            $minorName = sprintf('App\MinorDrop%02d', $i);
            $itemLocations[$minorName] = new ItemLocation(sprintf('src/MinorDrop%02d.php', $i), 10);
            $coverageChanged[$minorName] = new ItemDiff($minorName, ItemChangeType::Modified, new ItemMetrics(100, 100), new ItemMetrics(100, 95)); // -5% -> Minor
        }

        $diff = new QualityDiff(
            coverage: new CoverageDiff(current: new CoverageSummary(new ItemMetrics(100, 80)), changedItems: $coverageChanged),
            complexity: new ComplexityDiff(current: new ComplexitySummary(new ComplexityProjectMetrics(1, 1, 1, 10, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(35, 35.0, 35, 17)))),
            metadata: new SourceMetadata(itemLocations: $itemLocations, cognitiveHotspots: $cognitiveHotspots),
        );

        $report = $this->createFormatter()->format($diff);

        self::assertSame(2, $report->omittedErrors);
        self::assertSame(5, $report->omittedWarnings);
        self::assertCount(21, $report->lines); // 10 errors + 10 warnings + 1 notice

        // Errors come first
        for ($i = 0; $i < 10; ++$i) {
            self::assertStringStartsWith('::error ', $report->lines[$i]);
        }

        // Next 10 are warnings: 5 Major DiffRegressions BEFORE 5 Major Hotspots (Minors omitted)
        for ($i = 10; $i < 15; ++$i) {
            self::assertStringStartsWith('::warning ', $report->lines[$i]);
            self::assertStringContainsString('title=Coverage regression::', $report->lines[$i]);
        }
        for ($i = 15; $i < 20; ++$i) {
            self::assertStringStartsWith('::warning ', $report->lines[$i]);
            self::assertStringContainsString('title=Cognitive complexity hotspot::', $report->lines[$i]);
        }

        self::assertSame(
            '::notice title=Quality Notes::Showing 10 of 12 error(s) and 10 of 15 warning(s) due to GitHub Actions per-step annotation limit (10 per level). See the job summary or console output for all findings.',
            $report->lines[20],
        );
    }

    public function testTruncationNoticeHandlesSingleLevelOverflowAndSkipsNonRelativePaths(): void
    {
        // Errors-only overflow + 1 non-relative path
        $errorHotspots = [
            new MethodHotspot('App\Outside', 'outsideFn', '/outside/File.php', 5, 35.0),
        ];
        for ($i = 1; $i <= 11; ++$i) {
            $errorHotspots[] = new MethodHotspot('App\Err', sprintf('err%02d', $i), 'src/Err.php', $i, 35.0);
        }

        $errorsOnlyDiff = new QualityDiff(
            complexity: new ComplexityDiff(current: new ComplexitySummary(new ComplexityProjectMetrics(1, 1, 1, 10, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(35, 35.0, 35, 11)))),
            metadata: new SourceMetadata(cognitiveHotspots: $errorHotspots),
        );

        $errorsOnlyReport = $this->createFormatter()->format($errorsOnlyDiff);
        self::assertSame(1, $errorsOnlyReport->skippedNonRelativePaths);
        self::assertSame(1, $errorsOnlyReport->omittedErrors);
        self::assertSame(0, $errorsOnlyReport->omittedWarnings);
        self::assertCount(11, $errorsOnlyReport->lines);
        self::assertStringContainsString('Showing 10 of 11 error(s) due to', $errorsOnlyReport->lines[10]);

        // Warnings-only overflow
        $warningHotspots = [];
        for ($i = 1; $i <= 11; ++$i) {
            $warningHotspots[] = new MethodHotspot('App\Warn', sprintf('warn%02d', $i), 'src/Warn.php', $i, 20.0);
        }

        $warningsOnlyDiff = new QualityDiff(
            complexity: new ComplexityDiff(current: new ComplexitySummary(new ComplexityProjectMetrics(1, 1, 1, 10, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(20, 20.0, 20, 11)))),
            metadata: new SourceMetadata(cognitiveHotspots: $warningHotspots),
        );

        $warningsOnlyReport = $this->createFormatter()->format($warningsOnlyDiff);
        self::assertSame(0, $warningsOnlyReport->omittedErrors);
        self::assertSame(1, $warningsOnlyReport->omittedWarnings);
        self::assertCount(11, $warningsOnlyReport->lines);
        self::assertStringContainsString('Showing 10 of 11 warning(s) due to', $warningsOnlyReport->lines[10]);
    }

    private function createFormatter(): GitHubAnnotationsFormatter
    {
        return new GitHubAnnotationsFormatter(new CodeQualityFindingCollector());
    }
}
