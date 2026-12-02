<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Types\TypeBucket;

final readonly class MarkdownFormatter
{
    public function __construct(
        private UnifiedItemTableBuilder $unifiedTableBuilder,
    ) {
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): string
    {
        if ($diff->coverage !== null && $diff->complexity === null && $diff->types === null) {
            return $this->formatCoverageOnly($diff->coverage, $newFileCoverageThreshold);
        }

        return $this->formatMultiMetric($diff, $newFileCoverageThreshold);
    }

    private function formatCoverageOnly(CoverageDiff $diff, float $newFileCoverageThreshold = 0.0): string
    {
        $project = $diff->current->project;
        $crapSuffix = $this->formatCrapInlineSuffix(
            $project->maxCrap,
            $diff->projectMaxCrapDelta,
            $project->crapHotspots,
        );

        if ($diff->baseline === null) {
            return implode("\n", [
                sprintf('### %s Test Coverage: %.2f%%', ReportIcon::Summary->value, $project->percentage),
                '',
                sprintf(
                    '%d/%d statements%s · *No baseline coverage note found*',
                    $project->covered,
                    $project->statements,
                    $crapSuffix,
                ),
            ]) . "\n";
        }

        $shortCommit = $diff->baselineCommit !== null ? substr($diff->baselineCommit, 0, 7) : 'unknown';
        $behindSuffix = $this->formatBehindSuffix($diff->commitsBehindTarget);
        $delta = $diff->projectPercentageDelta ?? 0.0;
        $baselinePercentage = $diff->baseline->project->percentage;

        $emoji = $this->formatTrendBadge($delta <=> 0.0);
        [$deltaSuffix, $leadText] = match (true) {
            $delta > 0.0 => [sprintf(' (+%.2f%%)', $delta), sprintf('Up from %.2f%%', $baselinePercentage)],
            $delta < 0.0 => [sprintf(' (%.2f%%)', $delta), sprintf('Down from %.2f%%', $baselinePercentage)],
            default => ['', $diff->changedItems === [] ? 'No coverage changes' : 'Unchanged'],
        };

        $lines = [
            sprintf('### %s Test Coverage: %.2f%%%s', $emoji, $project->percentage, $deltaSuffix),
            '',
            sprintf(
                '%s vs `%s`%s · %d/%d statements%s',
                $leadText,
                $shortCommit,
                $behindSuffix,
                $project->covered,
                $project->statements,
                $crapSuffix,
            ),
        ];

        if ($diff->changedItems !== []) {
            $lines[] = '';
            $lines = $this->appendCoverageItemTable($lines, $diff->changedItems, $newFileCoverageThreshold);
        }

        return implode("\n", $lines) . "\n";
    }

    private function formatMultiMetric(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): string
    {
        $lines = [
            sprintf('### %s Quality Summary', ReportIcon::Summary->value),
            '',
            $this->formatBaselineHeaderLine($diff),
            '',
            '| Metric | Baseline | Current | Change |',
            '| :--- | ---: | ---: | :--- |',
        ];

        $lines = $this->appendSummaryRows($lines, $diff);
        $lines = $this->appendUnifiedChanges($lines, $diff, $newFileCoverageThreshold);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function appendSummaryRows(array $lines, QualityDiff $diff): array
    {
        if ($diff->coverage !== null) {
            $lines[] = $this->formatCoverageSummaryRow($diff->coverage);

            if ($diff->coverage->current->project->maxCrap !== null) {
                $lines[] = $this->formatCrapSummaryRow($diff->coverage);
            }
        }

        if ($diff->complexity !== null) {
            $lines[] = $this->formatCognitiveSummaryRow($diff->complexity);
            $lines[] = $this->formatCyclomaticSummaryRow($diff->complexity);
        }

        if ($diff->types !== null) {
            $lines[] = $this->formatTypeSummaryRow($diff->types);
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function appendUnifiedChanges(array $lines, QualityDiff $diff, float $newFileCoverageThreshold = 0.0): array
    {
        $rows = $this->unifiedTableBuilder->build($diff, $newFileCoverageThreshold);
        if ($rows === []) {
            return $lines;
        }

        $includeCoverage = $diff->coverage !== null;
        $includeCrap = $includeCoverage && array_any($rows, static fn (UnifiedItemRow $row): bool => $row->hasCrap());
        $includeComplexity = $diff->complexity !== null;
        $includeTypes = $diff->types !== null;

        $headers = ['Class / File'];
        if ($includeCoverage) {
            $headers[] = ReportIcon::TestCoverage->value . ' Coverage';
        }
        if ($includeCrap) {
            $headers[] = ReportIcon::Crap->value . ' CRAP';
        }
        if ($includeComplexity) {
            $headers[] = ReportIcon::CognitiveComplexity->value . ' Complexity (max)';
        }
        if ($includeTypes) {
            $headers[] = ReportIcon::TypeCoverage->value . ' Types';
        }

        $tableLines = [
            '| ' . implode(' | ', $headers) . ' |',
            '| ' . implode(' | ', array_fill(0, count($headers), ':---')) . ' |',
        ];

        foreach ($rows as $row) {
            $tableLines[] = $this->formatUnifiedRow(
                $row,
                $includeCoverage,
                $includeCrap,
                $includeComplexity,
                $includeTypes,
                $newFileCoverageThreshold,
            );
        }

        return $this->appendCollapsibleSection($lines, 'Changed Classes / Files', count($rows), $tableLines);
    }

    private function formatUnifiedRow(
        UnifiedItemRow $row,
        bool $includeCoverage,
        bool $includeCrap,
        bool $includeComplexity,
        bool $includeTypes,
        float $newFileCoverageThreshold,
    ): string {
        $escapedName = str_replace('|', '\|', $row->name);
        $nameCell = match (true) {
            $row->isRemovedEverywhere() => sprintf('%s ~~`%s`~~', ReportIcon::Removed->value, $escapedName),
            $row->isAddedEverywhere() => sprintf('%s `%s`', ReportIcon::Added->value, $escapedName),
            default => sprintf('`%s`', $escapedName),
        };
        $cells = [$nameCell];

        if ($includeCoverage) {
            $cells[] = $this->formatUnifiedCoverageCell($row, $newFileCoverageThreshold);
        }
        if ($includeCrap) {
            $cells[] = $this->formatUnifiedCrapCell($row);
        }
        if ($includeComplexity) {
            $cells[] = $this->formatUnifiedComplexityCell($row);
        }
        if ($includeTypes) {
            $cells[] = $this->formatUnifiedTypesCell($row);
        }

        return '| ' . implode(' | ', $cells) . ' |';
    }

    private function formatUnifiedCoverageCell(UnifiedItemRow $row, float $newFileCoverageThreshold): string
    {
        $diff = $row->coverageDiff;
        if ($diff === null) {
            return $row->currentCoverage !== null
                ? sprintf('%.2f%% (%d/%d)', $row->currentCoverage->percentage, $row->currentCoverage->covered, $row->currentCoverage->statements)
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $diff->baseline !== null
                ? $this->formatRemovedRatioCell($diff->baseline->percentage, $diff->baseline->covered, $diff->baseline->statements, $row->isRemovedEverywhere())
                : '—';
        }

        $curr = $diff->current;

        if ($diff->type === ItemChangeType::Added) {
            return $this->formatAddedUnifiedCoverageCell($diff, $curr, $row->isAddedEverywhere(), $newFileCoverageThreshold);
        }

        if ($diff->percentageDelta !== 0.0) {
            return sprintf('%.2f%% %s (%d/%d)', $curr->percentage, $this->formatFloatDeltaBadge($diff->percentageDelta), $curr->covered, $curr->statements);
        }

        if (($diff->statementsDelta !== 0 || $diff->coveredDelta !== 0) && $diff->baseline !== null) {
            return sprintf('%.2f%% (%d/%d → %d/%d)', $curr->percentage, $diff->baseline->covered, $diff->baseline->statements, $curr->covered, $curr->statements);
        }

        return sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements);
    }

    private function formatAddedUnifiedCoverageCell(
        ItemDiff $diff,
        ItemMetrics $curr,
        bool $addedEverywhere,
        float $newFileCoverageThreshold,
    ): string {
        if ($diff->isNewWithLowCoverage($newFileCoverageThreshold)) {
            $badge = $addedEverywhere
                ? ReportIcon::Warning->value . ' **Low**'
                : ReportIcon::Warning->value . ' **New (low)**';

            return sprintf('%.2f%% %s (%d/%d)', $curr->percentage, $badge, $curr->covered, $curr->statements);
        }

        return $addedEverywhere
            ? sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements)
            : sprintf('%.2f%% %s (%d/%d)', $curr->percentage, ReportIcon::Added->value, $curr->covered, $curr->statements);
    }

    private function formatRemovedRatioCell(float $percentage, int $numerator, int $denominator, bool $removedEverywhere): string
    {
        return $removedEverywhere
            ? sprintf('~~%.2f%% (%d/%d)~~', $percentage, $numerator, $denominator)
            : sprintf('~~%.2f%%~~ %s (~~%d/%d~~)', $percentage, ReportIcon::Removed->value, $numerator, $denominator);
    }

    private function formatUnifiedCrapCell(UnifiedItemRow $row): string
    {
        $diff = $row->coverageDiff;
        if ($diff?->type === ItemChangeType::Removed && $diff->baseline?->maxCrap !== null) {
            return $row->isRemovedEverywhere()
                ? sprintf('~~%.2f~~', $diff->baseline->maxCrap)
                : sprintf('~~%.2f~~ %s', $diff->baseline->maxCrap, ReportIcon::Removed->value);
        }

        $maxCrap = $row->currentCoverage?->maxCrap;
        if ($maxCrap === null) {
            return '—';
        }

        if ($diff?->type === ItemChangeType::Added) {
            $hotspots = ($row->currentCoverage->crapHotspots ?? 0) > 0
                ? sprintf(' (%d > 30)', $row->currentCoverage->crapHotspots)
                : '';

            return $row->isAddedEverywhere()
                ? sprintf('%.2f%s', $maxCrap, $hotspots)
                : sprintf('%.2f%s %s', $maxCrap, $hotspots, ReportIcon::Added->value);
        }

        if ($diff?->type === ItemChangeType::Modified && $diff->maxCrapDelta !== null && $diff->maxCrapDelta !== 0.0) {
            return sprintf('%.2f %s', $maxCrap, $this->formatFloatDeltaBadge($diff->maxCrapDelta, suffix: '', lowerIsBetter: true));
        }

        return sprintf('%.2f', $maxCrap);
    }

    private function formatUnifiedComplexityCell(UnifiedItemRow $row): string
    {
        $diff = $row->complexityDiff;
        if ($diff === null) {
            return $row->currentComplexity !== null
                ? $this->formatComplexitySnapshot($row->currentComplexity)
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $diff->baseline !== null
                ? sprintf($row->isRemovedEverywhere() ? '~~%s~~' : '~~%s~~ ' . ReportIcon::Removed->value, $this->formatComplexitySnapshot($diff->baseline))
                : '—';
        }

        $curr = $diff->current;

        if ($diff->type === ItemChangeType::Added) {
            $snapshot = $this->formatComplexitySnapshot($curr);

            return $row->isAddedEverywhere() ? $snapshot : sprintf('%s %s', $snapshot, ReportIcon::Added->value);
        }

        return $this->formatModifiedComplexityCell($row, $diff, $curr);
    }

    private function formatComplexitySnapshot(ComplexityItemMetrics $metrics): string
    {
        return sprintf(
            'cog %d (tot %d) · cyc %d (tot %d)',
            $metrics->cognitive->max,
            $metrics->cognitive->total,
            $metrics->cyclomatic->max,
            $metrics->cyclomatic->total,
        );
    }

    private function formatModifiedComplexityCell(UnifiedItemRow $row, ComplexityItemDiff $diff, ComplexityItemMetrics $curr): string
    {
        if (
            $diff->cognitiveMaxDelta === 0
            && $diff->cyclomaticMaxDelta === 0
            && $diff->cognitiveTotalDelta === 0
            && $diff->cyclomaticTotalDelta === 0
        ) {
            return $this->formatComplexitySnapshot($curr);
        }

        $badge = $this->formatTrendBadge($row->isComplexityWorse() ? 1 : -1, lowerIsBetter: true);
        $cogPart = $this->formatComplexityMetricPart('cog', $curr->cognitive->max, $curr->cognitive->total, $diff->cognitiveMaxDelta, $diff->cognitiveTotalDelta);
        $cycPart = $this->formatComplexityMetricPart('cyc', $curr->cyclomatic->max, $curr->cyclomatic->total, $diff->cyclomaticMaxDelta, $diff->cyclomaticTotalDelta);

        return sprintf('%s %s · %s', $badge, $cogPart, $cycPart);
    }

    private function formatComplexityMetricPart(string $label, int $max, int $total, int $maxDelta, int $totalDelta): string
    {
        if ($maxDelta !== 0) {
            $totalPart = $totalDelta !== 0
                ? sprintf('tot %d, **%s**', $total, $this->formatSignedInt($totalDelta))
                : sprintf('tot %d', $total);

            return sprintf('%s %d (**%s**, %s)', $label, $max, $this->formatSignedInt($maxDelta), $totalPart);
        }

        if ($totalDelta !== 0) {
            return sprintf('%s %d (tot %d, **%s**)', $label, $max, $total, $this->formatSignedInt($totalDelta));
        }

        return sprintf('%s %d (tot %d)', $label, $max, $total);
    }

    private function formatUnifiedTypesCell(UnifiedItemRow $row): string
    {
        $diff = $row->typesDiff;
        if ($diff === null) {
            return $row->currentTypes !== null
                ? sprintf('%.2f%% (%d/%d%s)', $row->currentTypes->percentage, $row->currentTypes->typed, $row->currentTypes->total, $this->formatInlineMixed($row->currentTypes->mixed))
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $this->formatRemovedUnifiedTypesCell($row, $diff);
        }

        $curr = $diff->current;
        $mixed = $this->formatInlineMixed($curr->mixed);

        if ($diff->type === ItemChangeType::Added) {
            return $row->isAddedEverywhere()
                ? sprintf('%.2f%% (%d/%d%s)', $curr->percentage, $curr->typed, $curr->total, $mixed)
                : sprintf('%.2f%% %s (%d/%d%s)', $curr->percentage, ReportIcon::Added->value, $curr->typed, $curr->total, $mixed);
        }

        return $this->formatModifiedUnifiedTypesCell($diff, $curr, $mixed);
    }

    private function formatRemovedUnifiedTypesCell(UnifiedItemRow $row, TypeCoverageItemDiff $diff): string
    {
        if ($diff->baseline === null) {
            return '—';
        }

        $base = $diff->baseline;
        $mixed = $this->formatInlineMixed($base->mixed);

        return $row->isRemovedEverywhere()
            ? sprintf('~~%.2f%% (%d/%d%s)~~', $base->percentage, $base->typed, $base->total, $mixed)
            : sprintf('~~%.2f%%~~ %s (~~%d/%d%s~~)', $base->percentage, ReportIcon::Removed->value, $base->typed, $base->total, $mixed);
    }

    private function formatModifiedUnifiedTypesCell(TypeCoverageItemDiff $diff, TypeBucket $curr, string $mixed): string
    {
        if ($diff->percentageDelta !== 0.0) {
            $mixedDeltaBadge = $diff->mixedDelta !== null && $diff->mixedDelta !== 0
                ? sprintf(' · mixed **%s**', $this->formatSignedInt($diff->mixedDelta))
                : '';

            return sprintf('%.2f%% %s%s (%d/%d%s)', $curr->percentage, $this->formatFloatDeltaBadge($diff->percentageDelta), $mixedDeltaBadge, $curr->typed, $curr->total, $mixed);
        }

        $ratioPart = $this->formatModifiedTypeRatio($diff, $curr);
        if ($diff->mixedDelta !== null && $diff->mixedDelta !== 0) {
            $badge = $this->formatTrendBadge($diff->mixedDelta, lowerIsBetter: true);

            return sprintf(
                '%.2f%% %s **mixed %s** (%s, %d→%d mixed)',
                $curr->percentage,
                $badge,
                $this->formatSignedInt($diff->mixedDelta),
                $ratioPart,
                $diff->baseline->mixed ?? 0,
                $curr->mixed ?? 0,
            );
        }

        return sprintf('%.2f%% (%s%s)', $curr->percentage, $ratioPart, $mixed);
    }

    private function formatModifiedTypeRatio(TypeCoverageItemDiff $diff, TypeBucket $curr): string
    {
        if ($diff->baseline !== null && ($diff->typedDelta !== 0 || $diff->totalDelta !== 0)) {
            return sprintf('%d/%d → %d/%d', $diff->baseline->typed, $diff->baseline->total, $curr->typed, $curr->total);
        }

        return sprintf('%d/%d', $curr->typed, $curr->total);
    }

    private function formatInlineMixed(?int $mixed): string
    {
        return ($mixed ?? 0) > 0 ? sprintf(', %d mixed', $mixed) : '';
    }

    /**
     * @param list<string>            $lines
     * @param array<string, ItemDiff> $changedItems
     *
     * @return list<string>
     */
    private function appendCoverageItemTable(array $lines, array $changedItems, float $newFileCoverageThreshold = 0.0): array
    {
        $lines[] = '| Class / File | Test Coverage | Change | Statements |';
        $lines[] = '| :--- | ---: | :--- | ---: |';

        foreach ($this->sortCoverageItems($changedItems, $newFileCoverageThreshold) as $itemDiff) {
            $lines[] = $this->formatCoverageItemRow($itemDiff, $newFileCoverageThreshold);
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param list<string> $contentLines
     *
     * @return list<string>
     */
    private function appendCollapsibleSection(array $lines, string $title, int $itemCount, array $contentLines): array
    {
        $lines[] = '';
        $lines[] = '<details>';
        $lines[] = sprintf('<summary><strong>%s</strong> (%d)</summary>', $title, $itemCount);
        $lines[] = '';
        array_push($lines, ...$contentLines);
        $lines[] = '';
        $lines[] = '</details>';

        return $lines;
    }

    private function formatCoverageSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null ? sprintf('%.2f%%', $base->percentage) : '—';
        $currStr = sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements);
        $changeStr = $this->formatFloatDeltaBadge($diff->projectPercentageDelta);

        return sprintf('| %s Test Coverage | %s | %s | %s |', ReportIcon::TestCoverage->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCrapSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base?->maxCrap !== null ? sprintf('%.2f', $base->maxCrap) : '—';
        $hotspots = ($curr->crapHotspots ?? 0) > 0 ? sprintf(' (%d > 30)', $curr->crapHotspots) : '';
        $currStr = sprintf('%.2f%s', $curr->maxCrap ?? 0.0, $hotspots);
        $changeStr = $this->formatFloatDeltaBadge(
            $diff->projectMaxCrapDelta,
            suffix: '',
            lowerIsBetter: true,
            missingBaselineText: '—',
        );

        return sprintf('| %s Max CRAP | %s | %s | %s |', ReportIcon::Crap->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCognitiveSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cognitive;
        $base = $diff->baseline?->project->cognitive;

        $baseHotspots = $base !== null ? $this->formatCognitiveHotspotsSuffix($base->hotspots) : '';
        $currHotspots = $this->formatCognitiveHotspotsSuffix($curr->hotspots);

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f%s', $base->max, $base->avg, $baseHotspots) : '—';
        $currStr = sprintf('max %d · avg %.2f%s', $curr->max, $curr->avg, $currHotspots);
        $changeStr = $this->formatComplexitySummaryChange(
            $diff->cognitiveMaxDelta,
            $diff->cognitiveAvgDelta,
            $diff->cognitiveHotspotsDelta ?? 0,
        );

        return sprintf('| %s Cognitive Complexity | %s | %s | %s |', ReportIcon::CognitiveComplexity->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCyclomaticSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cyclomatic;
        $base = $diff->baseline?->project->cyclomatic;

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f', $base->max, $base->avg) : '—';
        $currStr = sprintf('max %d · avg %.2f', $curr->max, $curr->avg);
        $changeStr = $this->formatComplexitySummaryChange(
            $diff->cyclomaticMaxDelta,
            $diff->cyclomaticAvgDelta,
        );

        return sprintf('| %s Cyclomatic Complexity | %s | %s | %s |', ReportIcon::CyclomaticComplexity->value, $baseStr, $currStr, $changeStr);
    }

    private function formatTypeSummaryRow(TypeCoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null
            ? sprintf('%.2f%%%s', $base->percentage, ($base->mixed ?? 0) > 0 ? sprintf(' (%d mixed)', $base->mixed) : '')
            : '—';
        $currStr = sprintf('%.2f%% (%d/%d%s)', $curr->percentage, $curr->typed, $curr->total, $this->formatInlineMixed($curr->mixed));
        $changeStr = $this->formatTypeSummaryChange($diff);

        return sprintf('| %s Type Coverage | %s | %s | %s |', ReportIcon::TypeCoverage->value, $baseStr, $currStr, $changeStr);
    }

    private function formatTypeSummaryChange(TypeCoverageDiff $diff): string
    {
        if ($diff->projectPercentageDelta === null) {
            return $this->formatFloatDeltaBadge(null);
        }

        if ($diff->projectPercentageDelta !== 0.0) {
            $change = $this->formatFloatDeltaBadge($diff->projectPercentageDelta);

            return $diff->projectMixedDelta !== null && $diff->projectMixedDelta !== 0
                ? sprintf('%s · mixed **%s**', $change, $this->formatSignedInt($diff->projectMixedDelta))
                : $change;
        }

        if ($diff->projectMixedDelta !== null && $diff->projectMixedDelta !== 0) {
            return sprintf(
                '%s **mixed %s**',
                $this->formatTrendBadge($diff->projectMixedDelta, lowerIsBetter: true),
                $this->formatSignedInt($diff->projectMixedDelta),
            );
        }

        return $this->formatFloatDeltaBadge(0.0);
    }

    private function formatCrapInlineSuffix(?float $maxCrap, ?float $delta, ?int $hotspots): string
    {
        if ($maxCrap === null) {
            return '';
        }

        $crapDelta = $delta !== null && $delta !== 0.0
            ? sprintf(' (%s)', $this->formatSignedFloat($delta))
            : '';
        $hotspotsSuffix = ($hotspots ?? 0) > 0
            ? sprintf(', %d > 30', $hotspots)
            : '';

        return sprintf(' · Max CRAP %.2f%s%s', $maxCrap, $crapDelta, $hotspotsSuffix);
    }

    private function formatBehindSuffix(int $commitsBehind): string
    {
        if ($commitsBehind <= 0) {
            return '';
        }

        return sprintf(' *(%d commit%s behind target)*', $commitsBehind, $commitsBehind === 1 ? '' : 's');
    }

    private function formatCognitiveHotspotsSuffix(?int $hotspots): string
    {
        if (($hotspots ?? 0) <= 0) {
            return '';
        }

        return sprintf(' (%d > %d)', $hotspots, ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD);
    }

    private function formatComplexitySummaryChange(?int $maxDelta, ?float $avgDelta, int $hotspotsDelta = 0): string
    {
        if ($maxDelta === null || $avgDelta === null) {
            return ReportIcon::Added->value . ' No baseline';
        }

        if ($maxDelta === 0 && $avgDelta === 0.0 && $hotspotsDelta === 0) {
            return $this->formatTrendBadge(0) . ' Unchanged';
        }

        $badge = $this->formatTrendBadge([$maxDelta, $hotspotsDelta, $avgDelta] <=> [0, 0, 0.0], lowerIsBetter: true);
        $parts = [];

        if ($maxDelta !== 0) {
            $parts[] = 'max ' . $this->formatSignedInt($maxDelta);
        }
        if ($avgDelta !== 0.0) {
            $parts[] = 'avg ' . $this->formatSignedFloat($avgDelta);
        }
        if ($hotspotsDelta !== 0) {
            $parts[] = 'hotspots ' . $this->formatSignedInt($hotspotsDelta);
        }

        return sprintf('%s **%s**', $badge, implode(' · ', $parts));
    }

    private function formatFloatDeltaBadge(
        ?float $delta,
        string $suffix = '%',
        bool $lowerIsBetter = false,
        string $missingBaselineText = ReportIcon::Added->value . ' No baseline',
    ): string {
        if ($delta === null) {
            return $missingBaselineText;
        }

        if ($delta === 0.0) {
            return $this->formatTrendBadge(0) . ' Unchanged';
        }

        return sprintf(
            '%s **%s%s**',
            $this->formatTrendBadge($delta <=> 0.0, $lowerIsBetter),
            $this->formatSignedFloat($delta),
            $suffix,
        );
    }

    private function formatTrendBadge(int $direction, bool $lowerIsBetter = false): string
    {
        $score = $lowerIsBetter ? -$direction : $direction;

        return match (true) {
            $score > 0 => ReportIcon::Improved->value,
            $score < 0 => ReportIcon::Regressed->value,
            default => ReportIcon::Unchanged->value,
        };
    }

    private function formatSignedInt(int $delta): string
    {
        return sprintf('%s%d', $delta > 0 ? '+' : '', $delta);
    }

    private function formatSignedFloat(float $delta): string
    {
        return sprintf('%s%.2f', $delta > 0.0 ? '+' : '', $delta);
    }

    /**
     * @param array<string, ItemDiff> $items
     *
     * @return list<ItemDiff>
     */
    private function sortCoverageItems(array $items, float $newFileCoverageThreshold = 0.0): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            static fn (ItemDiff $a, ItemDiff $b): int => $a->reportSortKey($newFileCoverageThreshold)
                <=> $b->reportSortKey($newFileCoverageThreshold),
        );

        return $sorted;
    }

    private function formatCoverageItemRow(ItemDiff $itemDiff, float $newFileCoverageThreshold = 0.0): string
    {
        $escapedName = str_replace('|', '\|', $itemDiff->name);

        if ($itemDiff->type === ItemChangeType::Removed) {
            $baseline = $itemDiff->baseline;
            $coverageStr = $baseline !== null ? sprintf('~~%.2f%%~~', $baseline->percentage) : '—';
            $statementsStr = $baseline !== null ? sprintf('~~%d/%d~~', $baseline->covered, $baseline->statements) : '—';

            return sprintf(
                '| ~~`%s`~~ | %s | %s Removed | %s |',
                $escapedName,
                $coverageStr,
                ReportIcon::Removed->value,
                $statementsStr,
            );
        }

        $current = $itemDiff->current;
        $coverageStr = $current !== null ? sprintf('%.2f%%', $current->percentage) : '—';
        $changeStr = $itemDiff->type === ItemChangeType::Added
            ? ($itemDiff->isNewWithLowCoverage($newFileCoverageThreshold)
                ? ReportIcon::Warning->value . ' **New (low coverage)**'
                : ReportIcon::Added->value . ' New')
            : $this->formatFloatDeltaBadge($itemDiff->percentageDelta);

        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
            && ($itemDiff->statementsDelta !== 0 || $itemDiff->coveredDelta !== 0)
            && $itemDiff->baseline !== null
            && $current !== null
        ) {
            $statementsStr = sprintf(
                '%d/%d → %d/%d',
                $itemDiff->baseline->covered,
                $itemDiff->baseline->statements,
                $current->covered,
                $current->statements,
            );
        } else {
            $statementsStr = $current !== null ? sprintf('%d/%d', $current->covered, $current->statements) : '—';
        }

        return sprintf(
            '| `%s` | %s | %s | %s |',
            $escapedName,
            $coverageStr,
            $changeStr,
            $statementsStr,
        );
    }

    private function formatBaselineHeaderLine(QualityDiff $diff): string
    {
        $groups = $this->groupSectionBaselines($diff);
        if ($groups === []) {
            return '*No baseline quality note found*';
        }

        if (count($groups) === 1) {
            $onlyGroup = reset($groups);

            return 'Compared against ' . $onlyGroup['formatted'];
        }

        $parts = array_map(
            static fn (array $group): string => sprintf('%s: %s', implode(', ', $group['labels']), $group['formatted']),
            $groups,
        );

        return 'Compared against ' . implode(' · ', $parts);
    }

    /**
     * @return array<string, array{formatted: string, labels: list<string>}>
     */
    private function groupSectionBaselines(QualityDiff $diff): array
    {
        /** @var array<string, ?object{baselineCommit: ?string, commitsBehindTarget: int}> $sections */
        $sections = [
            'Test Coverage' => $diff->coverage,
            'Complexity' => $diff->complexity,
            'Types' => $diff->types,
        ];

        /** @var array<string, array{formatted: string, labels: list<string>}> $groups */
        $groups = [];
        foreach ($sections as $label => $section) {
            if ($section === null || $section->baselineCommit === null) {
                continue;
            }

            $key = $section->baselineCommit . ':' . $section->commitsBehindTarget;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'formatted' => sprintf('`%s`%s', substr($section->baselineCommit, 0, 7), $this->formatBehindSuffix($section->commitsBehindTarget)),
                    'labels' => [],
                ];
            }

            $groups[$key]['labels'][] = $label;
        }

        return $groups;
    }
}
