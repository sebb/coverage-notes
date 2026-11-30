<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityDiffer;
use Sebb\QualityNotes\Diff\CoverageDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\TypeCoverageDiffer;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageProjectMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualityDifferTest extends TestCase
{
    public function testComplexityDifferDetectsChangesAndDeltas(): void
    {
        $baseline = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 4,
                ncloc: 100,
                cyclomatic: new ComplexityDistribution(total: 12, avg: 3.0, max: 6),
                cognitive: new ComplexityDistribution(total: 10, avg: 2.5, max: 8, hotspots: 0),
            ),
            items: [
                'App\A' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 50,
                    cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 4),
                    cognitive: new ComplexityDistribution(total: 4, avg: 2.0, max: 3, hotspots: 0),
                ),
                'App\Removed' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 50,
                    cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 6),
                    cognitive: new ComplexityDistribution(total: 6, avg: 3.0, max: 8, hotspots: 0),
                ),
            ],
        );

        $current = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 5,
                ncloc: 120,
                cyclomatic: new ComplexityDistribution(total: 15, avg: 3.0, max: 10),
                cognitive: new ComplexityDistribution(total: 22, avg: 4.4, max: 18, hotspots: 1),
            ),
            items: [
                'App\A' => new ComplexityItemMetrics(
                    methods: 3,
                    ncloc: 80,
                    cyclomatic: new ComplexityDistribution(total: 12, avg: 4.0, max: 10),
                    cognitive: new ComplexityDistribution(total: 20, avg: 6.67, max: 18, hotspots: 1),
                ),
                'App\Added' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 40,
                    cyclomatic: new ComplexityDistribution(total: 3, avg: 1.5, max: 2),
                    cognitive: new ComplexityDistribution(total: 2, avg: 1.0, max: 1, hotspots: 0),
                ),
            ],
        );

        $diff = (new ComplexityDiffer())->diff($current, $baseline, 'abcdef123456', commitsBehindTarget: 1);

        self::assertSame(10, $diff->cognitiveMaxDelta);
        self::assertSame(1.9, $diff->cognitiveAvgDelta);
        self::assertSame(1, $diff->cognitiveHotspotsDelta);
        self::assertSame(4, $diff->cyclomaticMaxDelta);
        self::assertSame(20, $diff->nclocDelta);
        self::assertSame(1, $diff->methodsDelta);
        self::assertCount(3, $diff->changedItems);
        self::assertSame(ItemChangeType::Modified, $diff->changedItems['App\A']->type);
        self::assertSame(15, $diff->changedItems['App\A']->cognitiveMaxDelta);
        self::assertSame(ItemChangeType::Added, $diff->changedItems['App\Added']->type);
        self::assertSame(ItemChangeType::Removed, $diff->changedItems['App\Removed']->type);
    }

    public function testTypeCoverageDifferAndCoverageCrapDeltas(): void
    {
        $typeBase = new TypeCoverageSummary(
            project: new TypeCoverageProjectMetrics(
                typed: 16,
                total: 20,
                params: new TypeBucket(8, 10),
                returns: new TypeBucket(6, 8),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\A' => new TypeBucket(16, 20),
            ],
        );

        $typeCurr = new TypeCoverageSummary(
            project: new TypeCoverageProjectMetrics(
                typed: 19,
                total: 20,
                params: new TypeBucket(10, 10),
                returns: new TypeBucket(7, 8),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\A' => new TypeBucket(19, 20),
            ],
        );

        $typeDiff = (new TypeCoverageDiffer())->diff($typeCurr, $typeBase, '1234567');
        self::assertSame(15.0, $typeDiff->projectPercentageDelta);
        self::assertSame(3, $typeDiff->projectTypedDelta);
        self::assertCount(1, $typeDiff->changedItems);
        self::assertSame(15.0, $typeDiff->changedItems['App\A']->percentageDelta);

        $covBase = new CoverageSummary(
            project: new ItemMetrics(100, 80, maxCrap: 35.0, crapHotspots: 1),
            items: ['App\A' => new ItemMetrics(100, 80, maxCrap: 35.0, crapHotspots: 1)],
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(100, 80, maxCrap: 12.0, crapHotspots: 0),
            items: ['App\A' => new ItemMetrics(100, 80, maxCrap: 12.0, crapHotspots: 0)],
        );

        $covDiff = (new CoverageDiffer())->diff($covCurr, $covBase, '1234567');
        self::assertSame(-23.0, $covDiff->projectMaxCrapDelta);
        self::assertSame(-1, $covDiff->projectCrapHotspotsDelta);
        self::assertCount(1, $covDiff->changedItems);
        self::assertSame(-23.0, $covDiff->changedItems['App\A']->maxCrapDelta);
    }
}
