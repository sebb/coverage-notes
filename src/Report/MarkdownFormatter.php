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
    public function format(QualityDiff $diff): string
    {
        if ($diff->coverage !== null && $diff->complexity === null && $diff->types === null) {
            return $this->formatCoverageOnly($diff->coverage);
        }

        return $this->formatMultiMetric($diff);
    }

    private function formatCoverageOnly(CoverageDiff $diff): string
    {
        $project = $diff->current->project;
        $crapSuffix = '';
        if ($project->maxCrap !== null) {
            $crapDelta = $diff->projectMaxCrapDelta !== null && $diff->projectMaxCrapDelta !== 0.0
                ? sprintf(' (%s%.2f)', $diff->projectMaxCrapDelta > 0.0 ? '+' : '', $diff->projectMaxCrapDelta)
                : '';
            $hotspotsSuffix = ($project->crapHotspots ?? 0) > 0
                ? sprintf(', %d > 30', $project->crapHotspots)
                : '';
            $crapSuffix = sprintf(' · Max CRAP %.2f%s%s', $project->maxCrap, $crapDelta, $hotspotsSuffix);
        }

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
        $commitsBehind = $diff->commitsBehindTarget;
        $behindSuffix = $commitsBehind > 0 ? sprintf(' *(%d commit%s behind target)*', $commitsBehind, $commitsBehind === 1 ? '' : 's') : '';
        $delta = $diff->projectPercentageDelta ?? 0.0;
        $baselinePercentage = $diff->baseline->project->percentage;

        [$emoji, $deltaSuffix, $leadText] = match (true) {
            $delta > 0.0 => ['🟢', sprintf(' (+%.2f%%)', $delta), sprintf('Up from %.2f%%', $baselinePercentage)],
            $delta < 0.0 => ['🔴', sprintf(' (%.2f%%)', $delta), sprintf('Down from %.2f%%', $baselinePercentage)],
            default => ['⚪', '', $diff->changedItems === [] ? 'No coverage changes' : 'Unchanged'],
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

        if ($diff->changedItems === []) {
            return implode("\n", $lines) . "\n";
        }

        $lines[] = '';
        $lines[] = '| Class / File | Coverage | Change | Statements |';
        $lines[] = '| :--- | ---: | :--- | ---: |';

        foreach ($this->sortCoverageItems($diff->changedItems) as $itemDiff) {
            $lines[] = $this->formatCoverageItemRow($itemDiff);
        }

        return implode("\n", $lines) . "\n";
    }

    private function formatMultiMetric(QualityDiff $diff): string
    {
        $lines = [
            '### 📊 Quality Summary',
            '',
            $this->formatBaselineHeaderLine($diff),
            '',
            '| Metric | Baseline | Current | Change |',
            '| :--- | ---: | ---: | :--- |',
        ];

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

        if ($diff->coverage !== null && $diff->coverage->changedItems !== []) {
            $lines[] = '';
            $lines[] = '#### Coverage Changes';
            $lines[] = '';
            $lines[] = '| Class / File | Coverage | Change | Statements |';
            $lines[] = '| :--- | ---: | :--- | ---: |';

            foreach ($this->sortCoverageItems($diff->coverage->changedItems) as $itemDiff) {
                $lines[] = $this->formatCoverageItemRow($itemDiff);
            }
        }

        if ($diff->complexity !== null && $diff->complexity->changedItems !== []) {
            $lines[] = '';
            $lines[] = '#### Complexity Changes';
            $lines[] = '';
            $lines[] = '| Class / File | Cognitive (Max/Total) | Cyclomatic (Max/Total) | Change |';
            $lines[] = '| :--- | ---: | ---: | :--- |';

            foreach ($this->sortComplexityItems($diff->complexity->changedItems) as $itemDiff) {
                $lines[] = $this->formatComplexityItemRow($itemDiff);
            }
        }

        if ($diff->types !== null && $diff->types->changedItems !== []) {
            $lines[] = '';
            $lines[] = '#### Type Coverage Changes';
            $lines[] = '';
            $lines[] = '| Class / File | Type Coverage | Change | Declarations |';
            $lines[] = '| :--- | ---: | :--- | ---: |';

            foreach ($this->sortTypeItems($diff->types->changedItems) as $itemDiff) {
                $lines[] = $this->formatTypeItemRow($itemDiff);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function formatCoverageSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null ? sprintf('%.2f%%', $base->percentage) : '—';
        $currStr = sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements);
        $delta = $diff->projectPercentageDelta;
        $changeStr = match (true) {
            $delta === null => '🆕 No baseline',
            $delta > 0.0 => sprintf('🟢 **+%.2f%%**', $delta),
            $delta < 0.0 => sprintf('🔴 **%.2f%%**', $delta),
            default => '⚪ Unchanged',
        };

        return sprintf('| Coverage | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    private function formatCrapSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base?->maxCrap !== null ? sprintf('%.2f', $base->maxCrap) : '—';
        $hotspots = ($curr->crapHotspots ?? 0) > 0 ? sprintf(' (%d > 30)', $curr->crapHotspots) : '';
        $currStr = sprintf('%.2f%s', $curr->maxCrap ?? 0.0, $hotspots);
        $delta = $diff->projectMaxCrapDelta;

        $changeStr = match (true) {
            $delta === null => '—',
            $delta < 0.0 => sprintf('🟢 **%.2f**', $delta),
            $delta > 0.0 => sprintf('🔴 **+%.2f**', $delta),
            default => '⚪ Unchanged',
        };

        return sprintf('| Max CRAP | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    private function formatCognitiveSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cognitive;
        $base = $diff->baseline?->project->cognitive;

        $baseHotspotCount = $base !== null ? ($base->hotspots ?? 0) : 0;
        $currHotspotCount = $curr->hotspots ?? 0;

        $baseHotspots = $baseHotspotCount > 0
            ? sprintf(' (%d > %d)', $baseHotspotCount, ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD)
            : '';
        $currHotspots = $currHotspotCount > 0
            ? sprintf(' (%d > %d)', $currHotspotCount, ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD)
            : '';

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f%s', $base->max, $base->avg, $baseHotspots) : '—';
        $currStr = sprintf('max %d · avg %.2f%s', $curr->max, $curr->avg, $currHotspots);

        $maxDelta = $diff->cognitiveMaxDelta;
        $avgDelta = $diff->cognitiveAvgDelta;
        $hotspotsDelta = $diff->cognitiveHotspotsDelta ?? 0;

        if ($maxDelta === null || $avgDelta === null) {
            $changeStr = '🆕 No baseline';
        } elseif ($maxDelta === 0 && $avgDelta === 0.0 && $hotspotsDelta === 0) {
            $changeStr = '⚪ Unchanged';
        } else {
            $isBetter = $maxDelta < 0 || ($maxDelta === 0 && ($hotspotsDelta < 0 || ($hotspotsDelta === 0 && $avgDelta < 0.0)));
            $isWorse = $maxDelta > 0 || ($maxDelta === 0 && ($hotspotsDelta > 0 || ($hotspotsDelta === 0 && $avgDelta > 0.0)));
            $badge = $isBetter ? '🟢' : ($isWorse ? '🔴' : '⚪');

            $parts = [];
            if ($maxDelta !== 0) {
                $parts[] = sprintf('max %s%d', $maxDelta > 0 ? '+' : '', $maxDelta);
            }
            if ($avgDelta !== 0.0) {
                $parts[] = sprintf('avg %s%.2f', $avgDelta > 0.0 ? '+' : '', $avgDelta);
            }
            if ($hotspotsDelta !== 0) {
                $parts[] = sprintf('hotspots %s%d', $hotspotsDelta > 0 ? '+' : '', $hotspotsDelta);
            }
            $changeStr = sprintf('%s **%s**', $badge, implode(' · ', $parts));
        }

        return sprintf('| Cognitive Complexity | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    private function formatCyclomaticSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cyclomatic;
        $base = $diff->baseline?->project->cyclomatic;

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f', $base->max, $base->avg) : '—';
        $currStr = sprintf('max %d · avg %.2f', $curr->max, $curr->avg);

        $maxDelta = $diff->cyclomaticMaxDelta;
        $avgDelta = $diff->cyclomaticAvgDelta;

        if ($maxDelta === null || $avgDelta === null) {
            $changeStr = '🆕 No baseline';
        } elseif ($maxDelta === 0 && $avgDelta === 0.0) {
            $changeStr = '⚪ Unchanged';
        } else {
            $isBetter = $maxDelta < 0 || ($maxDelta === 0 && $avgDelta < 0.0);
            $badge = $isBetter ? '🟢' : '🔴';

            $parts = [];
            if ($maxDelta !== 0) {
                $parts[] = sprintf('max %s%d', $maxDelta > 0 ? '+' : '', $maxDelta);
            }
            if ($avgDelta !== 0.0) {
                $parts[] = sprintf('avg %s%.2f', $avgDelta > 0.0 ? '+' : '', $avgDelta);
            }
            $changeStr = sprintf('%s **%s**', $badge, implode(' · ', $parts));
        }

        return sprintf('| Cyclomatic Complexity | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    private function formatTypeSummaryRow(TypeCoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null ? sprintf('%.2f%%', $base->percentage) : '—';
        $currStr = sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->typed, $curr->total);
        $delta = $diff->projectPercentageDelta;
        $changeStr = match (true) {
            $delta === null => '🆕 No baseline',
            $delta > 0.0 => sprintf('🟢 **+%.2f%%**', $delta),
            $delta < 0.0 => sprintf('🔴 **%.2f%%**', $delta),
            default => '⚪ Unchanged',
        };

        return sprintf('| Type Coverage | %s | %s | %s |', $baseStr, $currStr, $changeStr);
    }

    /**
     * @param array<string, ItemDiff> $items
     *
     * @return list<ItemDiff>
     */
    private function sortCoverageItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (ItemDiff $a, ItemDiff $b): int => $this->coverageItemSortKey($a) <=> $this->coverageItemSortKey($b),
        );

        return $sorted;
    }

    /**
     * @return array{int, float, string}
     */
    private function coverageItemSortKey(ItemDiff $item): array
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

    private function formatCoverageItemRow(ItemDiff $itemDiff): string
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
            ? '🆕 New'
            : match (true) {
                $itemDiff->percentageDelta > 0.0 => sprintf('🟢 **+%.2f%%**', $itemDiff->percentageDelta),
                $itemDiff->percentageDelta < 0.0 => sprintf('🔴 **%.2f%%**', $itemDiff->percentageDelta),
                default => '⚪ Unchanged',
            };

        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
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

        if ($itemDiff->type === ItemChangeType::Added) {
            return sprintf('| `%s` | %s | %s | 🆕 New |', $escapedName, $cogStr, $cycStr);
        }

        $cogMaxDelta = $itemDiff->cognitiveMaxDelta;
        $cycMaxDelta = $itemDiff->cyclomaticMaxDelta;
        $cogTotalDelta = $itemDiff->cognitiveTotalDelta;

        if ($cogMaxDelta === 0 && $cycMaxDelta === 0 && $cogTotalDelta === 0) {
            $changeStr = '⚪ Unchanged';
        } else {
            $isWorse = $cogMaxDelta > 0 || ($cogMaxDelta === 0 && ($cycMaxDelta > 0 || $cogTotalDelta > 0));
            $badge = $isWorse ? '🔴' : '🟢';
            $parts = [];
            if ($cogMaxDelta !== 0) {
                $parts[] = sprintf('cog max %s%d', $cogMaxDelta > 0 ? '+' : '', $cogMaxDelta);
            } elseif ($cogTotalDelta !== 0) {
                $parts[] = sprintf('cog total %s%d', $cogTotalDelta > 0 ? '+' : '', $cogTotalDelta);
            }
            if ($cycMaxDelta !== 0) {
                $parts[] = sprintf('cyc max %s%d', $cycMaxDelta > 0 ? '+' : '', $cycMaxDelta);
            }
            $changeStr = sprintf('%s **%s**', $badge, implode(' · ', $parts));
        }

        return sprintf('| `%s` | %s | %s | %s |', $escapedName, $cogStr, $cycStr, $changeStr);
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
            : match (true) {
                $itemDiff->percentageDelta > 0.0 => sprintf('🟢 **+%.2f%%**', $itemDiff->percentageDelta),
                $itemDiff->percentageDelta < 0.0 => sprintf('🔴 **%.2f%%**', $itemDiff->percentageDelta),
                default => '⚪ Unchanged',
            };

        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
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
                $shortCommit = substr($section->baselineCommit, 0, 7);
                $behindSuffix = $section->commitsBehindTarget > 0
                    ? sprintf(' *(%d commit%s behind target)*', $section->commitsBehindTarget, $section->commitsBehindTarget === 1 ? '' : 's')
                    : '';
                $groups[$key] = [
                    'formatted' => sprintf('`%s`%s', $shortCommit, $behindSuffix),
                    'labels' => [],
                ];
            }

            $groups[$key]['labels'][] = $label;
        }

        if ($groups === []) {
            return '*No baseline quality note found*';
        }

        if (count($groups) === 1) {
            $onlyGroup = reset($groups);

            return 'Compared against ' . $onlyGroup['formatted'];
        }

        $parts = [];
        foreach ($groups as $group) {
            $parts[] = sprintf('%s: %s', implode(', ', $group['labels']), $group['formatted']);
        }

        return 'Compared against ' . implode(' · ', $parts);
    }
}
