<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\CoverageDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Report\MarkdownFormatter;
use Sebb\QualityNotes\Report\UnifiedItemTableBuilder;

final class CoverageDifferTest extends TestCase
{
    public function testDetectsAddedModifiedAndRemovedItems(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 80),
            items: [
                'App\Service\PaymentService' => new ItemMetrics(statements: 50, covered: 40),
                'App\Legacy\OldHelper' => new ItemMetrics(statements: 20, covered: 20),
                'App\Unchanged\StableClass' => new ItemMetrics(statements: 30, covered: 20),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 85),
            items: [
                'App\Service\PaymentService' => new ItemMetrics(statements: 50, covered: 45),
                'App\Validator\CouponValidator' => new ItemMetrics(statements: 20, covered: 20),
                'App\Unchanged\StableClass' => new ItemMetrics(statements: 30, covered: 20),
            ],
        );

        $differ = new CoverageDiffer();
        $diff = $differ->diff($current, $baseline, 'a1b2c3d4e5f6');

        self::assertSame(5.0, $diff->projectPercentageDelta);
        self::assertCount(3, $diff->changedItems);

        self::assertSame(ItemChangeType::Removed, $diff->changedItems['App\Legacy\OldHelper']->type);
        self::assertSame(ItemChangeType::Modified, $diff->changedItems['App\Service\PaymentService']->type);
        self::assertSame(10.0, $diff->changedItems['App\Service\PaymentService']->percentageDelta);
        self::assertSame(ItemChangeType::Added, $diff->changedItems['App\Validator\CouponValidator']->type);

        $markdown = (new MarkdownFormatter(new UnifiedItemTableBuilder()))->format(new QualityDiff(coverage: $diff));
        self::assertStringContainsString('### 🟢 Test Coverage: 85.00% (+5.00%)', $markdown);
        self::assertStringContainsString('Up from 80.00% vs `a1b2c3d` · 85/100 statements', $markdown);
        self::assertStringContainsString('| `App\Validator\CouponValidator` | 100.00% | 🆕 New | 20/20 |', $markdown);
        self::assertStringContainsString('| `App\Service\PaymentService` | 90.00% | 🟢 **+10.00%** | 45/50 |', $markdown);
        self::assertStringContainsString('| ~~`App\Legacy\OldHelper`~~ | ~~100.00%~~ | 🗑️ Removed | ~~20/20~~ |', $markdown);
    }

    public function testItemDiffDetectsNewItemsWithLowCoverage(): void
    {
        $zeroAdded = new ItemDiff(
            name: 'App\NewZero',
            type: ItemChangeType::Added,
            baseline: null,
            current: new ItemMetrics(statements: 10, covered: 0),
        );
        self::assertTrue($zeroAdded->isNewWithLowCoverage());
        self::assertTrue($zeroAdded->isNewWithLowCoverage(80.0));

        $partialAdded = new ItemDiff(
            name: 'App\NewPartial',
            type: ItemChangeType::Added,
            baseline: null,
            current: new ItemMetrics(statements: 10, covered: 5),
        );
        self::assertFalse($partialAdded->isNewWithLowCoverage());
        self::assertTrue($partialAdded->isNewWithLowCoverage(80.0));

        $thresholdMetAdded = new ItemDiff(
            name: 'App\NewThresholdMet',
            type: ItemChangeType::Added,
            baseline: null,
            current: new ItemMetrics(statements: 10, covered: 8),
        );
        self::assertFalse($thresholdMetAdded->isNewWithLowCoverage(80.0));

        $emptyAdded = new ItemDiff(
            name: 'App\NewEmpty',
            type: ItemChangeType::Added,
            baseline: null,
            current: new ItemMetrics(statements: 0, covered: 0),
        );
        self::assertFalse($emptyAdded->isNewWithLowCoverage());
        self::assertFalse($emptyAdded->isNewWithLowCoverage(80.0));

        $modifiedZero = new ItemDiff(
            name: 'App\ModifiedZero',
            type: ItemChangeType::Modified,
            baseline: new ItemMetrics(statements: 10, covered: 5),
            current: new ItemMetrics(statements: 10, covered: 0),
        );
        self::assertFalse($modifiedZero->isNewWithLowCoverage(80.0));

        $removed = new ItemDiff(
            name: 'App\Removed',
            type: ItemChangeType::Removed,
            baseline: new ItemMetrics(statements: 10, covered: 0),
            current: null,
        );
        self::assertFalse($removed->isNewWithLowCoverage(80.0));
    }
}
