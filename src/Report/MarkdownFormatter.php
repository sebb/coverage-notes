<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;

final readonly class MarkdownFormatter
{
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
                sprintf('### 📊 Coverage: %.2f%%', $project->percentage),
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
            sprintf('### %s Coverage: %.2f%%%s', $emoji, $project->percentage, $deltaSuffix),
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
            '### 📊 Quality Summary',
            '',
            $this->formatBaselineHeaderLine($diff),
            '',
            '| Metric | Baseline | Current | Change |',
            '| :--- | ---: | ---: | :--- |',
        ];

        $lines = $this->appendSummaryRows($lines, $diff);
        $lines = $this->appendCoverageChanges($lines, $diff->coverage, $newFileCoverageThreshold);
        $lines = $this->appendComplexityChanges($lines, $diff->complexity);
        $lines = $this->appendTypeChanges($lines, $diff->types);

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
    private function appendCoverageChanges(array $lines, ?CoverageDiff $diff, float $newFileCoverageThreshold = 0.0): array
    {
        if ($diff === null || $diff->changedItems === []) {
            return $lines;
        }

        return $this->appendCollapsibleSection(
            $lines,
            'Coverage Changes',
            count($diff->changedItems),
            $this->appendCoverageItemTable([], $diff->changedItems, $newFileCoverageThreshold),
        );
    }

    /**
     * @param list<string>            $lines
     * @param array<string, ItemDiff> $changedItems
     *
     * @return list<string>
     */
    private function appendCoverageItemTable(array $lines, array $changedItems, float $newFileCoverageThreshold = 0.0): array
    {
        $lines[] = '| Class / File | Coverage | Change | Statements |';
        $lines[] = '| :--- | ---: | :--- | ---: |';

        foreach ($this->sortCoverageItems($changedItems, $newFileCoverageThreshold) as $itemDiff) {
            $lines[] = $this->formatCoverageItemRow($itemDiff, $newFileCoverageThreshold);
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function appendComplexityChanges(array $lines, ?ComplexityDiff $diff): array
    {
        if ($diff === null || $diff->changedItems === []) {
            return $lines;
        }

        $tableLines = [
            '| Class / File | Cognitive (Max/Total) | Cyclomatic (Max/Total) | Change |',
            '| :--- | ---: | ---: | :--- |',
        ];

        foreach ($this->sortComplexityItems($diff->changedItems) as $itemDiff) {
            $tableLines[] = $this->formatComplexityItemRow($itemDiff);
        }

        return $this->appendCollapsibleSection($lines, 'Complexity Changes', count($diff->changedItems), $tableLines);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function appendTypeChanges(array $lines, ?TypeCoverageDiff $diff): array
    {
        if ($diff === null || $diff->changedItems === []) {
            return $lines;
        }

        $tableLines = [
            '| Class / File | Type Coverage | Change | Declarations |',
            '| :--- | ---: | :--- | ---: |',
        ];

        foreach ($this->sortTypeItems($diff->changedItems) as $itemDiff) {
            $tableLines[] = $this->formatTypeItemRow($itemDiff);
        }

        return $this->appendCollapsibleSection($lines, 'Type Coverage Changes', count($diff->changedItems), $tableLines);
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

        return sprintf('| Coverage | %s | %s | %s |', $baseStr, $currStr, $changeStr);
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

        return sprintf('| Max CRAP | %s | %s | %s |', $baseStr, $currStr, $changeStr);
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

        return sprintf('| Cognitive Complexity | %s | %s | %s |', $baseStr, $currStr, $changeStr);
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

        return sprintf('| Cyclomatic Complexity | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    private function formatTypeSummaryRow(TypeCoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null ? sprintf('%.2f%%', $base->percentage) : '—';
        $currStr = sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->typed, $curr->total);
        $changeStr = $this->formatFloatDeltaBadge($diff->projectPercentageDelta);

        return sprintf('| Type Coverage | %s | %s | %s |', $baseStr, $currStr, $changeStr);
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
            return '🆕 No baseline';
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
        string $missingBaselineText = '🆕 No baseline',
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
            $score > 0 => '🟢',
            $score < 0 => '🔴',
            default => '⚪',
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
            fn (ItemDiff $a, ItemDiff $b): int => $this->coverageItemSortKey($a, $newFileCoverageThreshold)
                <=> $this->coverageItemSortKey($b, $newFileCoverageThreshold),
        );

        return $sorted;
    }

    /**
     * @return array{int, float, string}
     */
    private function coverageItemSortKey(ItemDiff $item, float $newFileCoverageThreshold = 0.0): array
    {
        return match ($item->type) {
            ItemChangeType::Added => $item->isNewWithLowCoverage($newFileCoverageThreshold)
                ? [1, $item->current->percentage ?? 0.0, $item->name]
                : [2, 0.0, $item->name],
            ItemChangeType::Removed => [5, 0.0, $item->name],
            ItemChangeType::Modified => match (true) {
                $item->percentageDelta < 0.0 => [0, $item->percentageDelta, $item->name],
                $item->percentageDelta > 0.0 => [3, -$item->percentageDelta, $item->name],
                default => [4, 0.0, $item->name],
            },
        };
    }

    private function formatCoverageItemRow(ItemDiff $itemDiff, float $newFileCoverageThreshold = 0.0): string
    {
        $escapedName = str_replace('|', '\|', $itemDiff->name);

        if ($itemDiff->type === ItemChangeType::Removed) {
            $baseline = $itemDiff->baseline;
            $coverageStr = $baseline !== null ? sprintf('~~%.2f%%~~', $baseline->percentage) : '—';
            $statementsStr = $baseline !== null ? sprintf('~~%d/%d~~', $baseline->covered, $baseline->statements) : '—';

            return sprintf(
                '| ~~`%s`~~ | %s | 🗑️ Removed | %s |',
                $escapedName,
                $coverageStr,
                $statementsStr,
            );
        }

        $current = $itemDiff->current;
        $coverageStr = $current !== null ? sprintf('%.2f%%', $current->percentage) : '—';
        $changeStr = $itemDiff->type === ItemChangeType::Added
            ? ($itemDiff->isNewWithLowCoverage($newFileCoverageThreshold) ? '⚠️ **New (low coverage)**' : '🆕 New')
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

    /**
     * @param array<string, ComplexityItemDiff> $items
     *
     * @return list<ComplexityItemDiff>
     */
    private function sortComplexityItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (ComplexityItemDiff $a, ComplexityItemDiff $b): int => $this->complexityItemSortKey($a) <=> $this->complexityItemSortKey($b),
        );

        return $sorted;
    }

    /**
     * @return array{int, int, string}
     */
    private function complexityItemSortKey(ComplexityItemDiff $item): array
    {
        return match ($item->type) {
            ItemChangeType::Added => [1, -$item->cognitiveMaxDelta, $item->name],
            ItemChangeType::Removed => [4, 0, $item->name],
            ItemChangeType::Modified => match (true) {
                $item->cognitiveMaxDelta > 0 || $item->cognitiveTotalDelta > 0 || $item->cyclomaticMaxDelta > 0 => [0, -$item->cognitiveMaxDelta, $item->name],
                $item->cognitiveMaxDelta < 0 || $item->cognitiveTotalDelta < 0 || $item->cyclomaticMaxDelta < 0 => [2, $item->cognitiveMaxDelta, $item->name],
                default => [3, 0, $item->name],
            },
        };
    }

    private function formatComplexityItemRow(ComplexityItemDiff $itemDiff): string
    {
        $escapedName = str_replace('|', '\|', $itemDiff->name);

        if ($itemDiff->type === ItemChangeType::Removed) {
            $base = $itemDiff->baseline;
            $cogStr = $base !== null ? sprintf('~~%d / %d~~', $base->cognitive->max, $base->cognitive->total) : '—';
            $cycStr = $base !== null ? sprintf('~~%d / %d~~', $base->cyclomatic->max, $base->cyclomatic->total) : '—';

            return sprintf('| ~~`%s`~~ | %s | %s | 🗑️ Removed |', $escapedName, $cogStr, $cycStr);
        }

        $curr = $itemDiff->current;
        $cogStr = $curr !== null ? sprintf('%d / %d', $curr->cognitive->max, $curr->cognitive->total) : '—';
        $cycStr = $curr !== null ? sprintf('%d / %d', $curr->cyclomatic->max, $curr->cyclomatic->total) : '—';
        $changeStr = $itemDiff->type === ItemChangeType::Added
            ? '🆕 New'
            : $this->formatComplexityItemChange($itemDiff);

        return sprintf('| `%s` | %s | %s | %s |', $escapedName, $cogStr, $cycStr, $changeStr);
    }

    private function formatComplexityItemChange(ComplexityItemDiff $itemDiff): string
    {
        $cogMaxDelta = $itemDiff->cognitiveMaxDelta;
        $cycMaxDelta = $itemDiff->cyclomaticMaxDelta;
        $cogTotalDelta = $itemDiff->cognitiveTotalDelta;

        if ($cogMaxDelta === 0 && $cycMaxDelta === 0 && $cogTotalDelta === 0) {
            return $this->formatTrendBadge(0) . ' Unchanged';
        }

        $isWorse = $cogMaxDelta > 0 || ($cogMaxDelta === 0 && ($cycMaxDelta > 0 || $cogTotalDelta > 0));
        $badge = $this->formatTrendBadge($isWorse ? 1 : -1, lowerIsBetter: true);

        $parts = [];
        if ($cogMaxDelta !== 0) {
            $parts[] = 'cog max ' . $this->formatSignedInt($cogMaxDelta);
        } elseif ($cogTotalDelta !== 0) {
            $parts[] = 'cog total ' . $this->formatSignedInt($cogTotalDelta);
        }
        if ($cycMaxDelta !== 0) {
            $parts[] = 'cyc max ' . $this->formatSignedInt($cycMaxDelta);
        }

        return sprintf('%s **%s**', $badge, implode(' · ', $parts));
    }

    /**
     * @param array<string, TypeCoverageItemDiff> $items
     *
     * @return list<TypeCoverageItemDiff>
     */
    private function sortTypeItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (TypeCoverageItemDiff $a, TypeCoverageItemDiff $b): int => $this->typeItemSortKey($a) <=> $this->typeItemSortKey($b),
        );

        return $sorted;
    }

    /**
     * @return array{int, float, string}
     */
    private function typeItemSortKey(TypeCoverageItemDiff $item): array
    {
        return match ($item->type) {
            ItemChangeType::Added => [1, 0.0, $item->name],
            ItemChangeType::Removed => [4, 0.0, $item->name],
            ItemChangeType::Modified => match (true) {
                $item->percentageDelta < 0.0 => [0, $item->percentageDelta, $item->name],
                $item->percentageDelta > 0.0 => [2, -$item->percentageDelta, $item->name],
                default => [3, 0.0, $item->name],
            },
        };
    }

    private function formatTypeItemRow(TypeCoverageItemDiff $itemDiff): string
    {
        $escapedName = str_replace('|', '\|', $itemDiff->name);

        if ($itemDiff->type === ItemChangeType::Removed) {
            $base = $itemDiff->baseline;
            $pctStr = $base !== null ? sprintf('~~%.2f%%~~', $base->percentage) : '—';
            $declStr = $base !== null ? sprintf('~~%d/%d~~', $base->typed, $base->total) : '—';

            return sprintf('| ~~`%s`~~ | %s | 🗑️ Removed | %s |', $escapedName, $pctStr, $declStr);
        }

        $curr = $itemDiff->current;
        $pctStr = $curr !== null ? sprintf('%.2f%%', $curr->percentage) : '—';
        $changeStr = $itemDiff->type === ItemChangeType::Added
            ? '🆕 New'
            : $this->formatFloatDeltaBadge($itemDiff->percentageDelta);

        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
            && ($itemDiff->typedDelta !== 0 || $itemDiff->totalDelta !== 0)
            && $itemDiff->baseline !== null
            && $curr !== null
        ) {
            $declStr = sprintf(
                '%d/%d → %d/%d',
                $itemDiff->baseline->typed,
                $itemDiff->baseline->total,
                $curr->typed,
                $curr->total,
            );
        } else {
            $declStr = $curr !== null ? sprintf('%d/%d', $curr->typed, $curr->total) : '—';
        }

        return sprintf('| `%s` | %s | %s | %s |', $escapedName, $pctStr, $changeStr, $declStr);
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
            'Coverage' => $diff->coverage,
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
