<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class ConsoleFormatter
{
    public function render(QualityDiff $diff, OutputInterface $output, float $newFileCoverageThreshold = 0.0): void
    {
        $hasPreviousSection = false;

        if ($diff->coverage !== null) {
            $this->renderCoverage($diff->coverage, $output, $newFileCoverageThreshold);
            $hasPreviousSection = true;
        }

        if ($diff->complexity !== null) {
            if ($hasPreviousSection) {
                $output->writeln('');
            }
            $this->renderComplexity($diff->complexity, $output);
            $hasPreviousSection = true;
        }

        if ($diff->types !== null) {
            if ($hasPreviousSection) {
                $output->writeln('');
            }
            $this->renderTypes($diff->types, $output);
        }
    }

    private function renderCoverage(CoverageDiff $diff, OutputInterface $output, float $newFileCoverageThreshold = 0.0): void
    {
        $project = $diff->current->project;
        $crapSuffix = $this->formatCoverageCrapSuffix($project->maxCrap, $project->crapHotspots);

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Test Coverage:</info> <options=bold>%.2f%%</> (%d/%d statements%s) — <comment>no baseline note found</comment>',
                $project->percentage,
                $project->covered,
                $project->statements,
                $crapSuffix,
            ));

            return;
        }

        $percentageDelta = $diff->projectPercentageDelta ?? 0.0;
        if ($percentageDelta === 0.0) {
            $output->writeln(sprintf(
                '<info>Test Coverage:</info> <options=bold>%.2f%%</> (<fg=gray>unchanged</> vs %s | %d/%d statements%s)',
                $project->percentage,
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->covered,
                $project->statements,
                $crapSuffix,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Test Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs %s | %d/%d statements%s)',
                $diff->baseline->project->percentage,
                $project->percentage,
                $this->formatColoredPercentDelta($percentageDelta),
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->covered,
                $project->statements,
                $crapSuffix,
            ));
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level coverage changes.');

            return;
        }

        $this->renderCoverageTable($diff->changedItems, $output, $newFileCoverageThreshold);
    }

    /**
     * @param array<string, ItemDiff> $changedItems
     */
    private function renderCoverageTable(array $changedItems, OutputInterface $output, float $newFileCoverageThreshold = 0.0): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta', 'Statements']);

        $sortedItems = array_values($changedItems);
        usort(
            $sortedItems,
            static fn (ItemDiff $a, ItemDiff $b): int => $a->reportSortKey($newFileCoverageThreshold)
                <=> $b->reportSortKey($newFileCoverageThreshold),
        );

        foreach ($sortedItems as $itemDiff) {
            $isLowCoverageNew = $itemDiff->isNewWithLowCoverage($newFileCoverageThreshold);
            $stmtsStr = $this->formatCountRatio(
                $itemDiff->type,
                $itemDiff->percentageDelta,
                $itemDiff->baseline?->covered,
                $itemDiff->baseline?->statements,
                $itemDiff->current?->covered,
                $itemDiff->current?->statements,
            );

            $table->addRow([
                $this->formatChangeStatus($itemDiff->type, $itemDiff->percentageDelta <=> 0.0, $isLowCoverageNew),
                $itemDiff->name,
                $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A',
                $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A',
                $this->formatItemPercentDelta($itemDiff->type, $itemDiff->percentageDelta, $isLowCoverageNew),
                $stmtsStr,
            ]);
        }

        $table->render();
    }

    private function renderComplexity(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Complexity:</info> Cognitive max <options=bold>%d</> (avg %.2f, %d hotspots), Cyclomatic max <options=bold>%d</> (avg %.2f) — <comment>no baseline note found</comment>',
                $project->cognitive->max,
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
                $project->cyclomatic->max,
                $project->cyclomatic->avg,
            ));

            return;
        }

        $this->renderCognitiveSummary($diff, $output);
        $this->renderCyclomaticSummary($diff, $output);

        if ($diff->changedItems === []) {
            $output->writeln('No item-level complexity changes.');

            return;
        }

        $this->renderComplexityTable($diff->changedItems, $output);
    }

    private function renderCognitiveSummary(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $maxDelta = $diff->cognitiveMaxDelta ?? 0;
        $avgDelta = $diff->cognitiveAvgDelta ?? 0.0;
        $hotspotsDelta = $diff->cognitiveHotspotsDelta ?? 0;
        $baselineRef = $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget);

        if ($maxDelta !== 0) {
            $output->writeln(sprintf(
                '<info>Cognitive Complexity:</info> max %d ➔ <options=bold>%d</> (%s vs %s | avg %.2f, %d hotspots)',
                $diff->baseline?->project->cognitive->max ?? 0,
                $project->cognitive->max,
                $this->formatColoredIntDelta($maxDelta, lowerIsBetter: true),
                $baselineRef,
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
            ));

            return;
        }

        $deltaText = ($avgDelta === 0.0 && $hotspotsDelta === 0)
            ? '<fg=gray>unchanged</>'
            : $this->formatFlatMaxComplexityDelta($avgDelta, $hotspotsDelta);

        $output->writeln(sprintf(
            '<info>Cognitive Complexity:</info> max <options=bold>%d</> (%s vs %s | avg %.2f, %d hotspots)',
            $project->cognitive->max,
            $deltaText,
            $baselineRef,
            $project->cognitive->avg,
            $project->cognitive->hotspots ?? 0,
        ));
    }

    private function renderCyclomaticSummary(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $maxDelta = $diff->cyclomaticMaxDelta ?? 0;
        $avgDelta = $diff->cyclomaticAvgDelta ?? 0.0;

        if ($maxDelta !== 0) {
            $output->writeln(sprintf(
                '<info>Cyclomatic Complexity:</info> max %d ➔ <options=bold>%d</> (%s | avg %.2f, %d methods)',
                $diff->baseline?->project->cyclomatic->max ?? 0,
                $project->cyclomatic->max,
                $this->formatColoredIntDelta($maxDelta, lowerIsBetter: true),
                $project->cyclomatic->avg,
                $project->methods,
            ));

            return;
        }

        $deltaText = $avgDelta === 0.0
            ? '<fg=gray>unchanged</>'
            : $this->formatFlatMaxComplexityDelta($avgDelta);

        $output->writeln(sprintf(
            '<info>Cyclomatic Complexity:</info> max <options=bold>%d</> (%s | avg %.2f, %d methods)',
            $project->cyclomatic->max,
            $deltaText,
            $project->cyclomatic->avg,
            $project->methods,
        ));
    }

    /**
     * @param array<string, ComplexityItemDiff> $changedItems
     */
    private function renderComplexityTable(array $changedItems, OutputInterface $output): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Cognitive (Max/Tot)', 'Cyclomatic (Max/Tot)', 'Delta']);

        foreach ($changedItems as $itemDiff) {
            $table->addRow($this->buildComplexityRow($itemDiff));
        }

        $table->render();
    }

    /**
     * @return list<string>
     */
    private function buildComplexityRow(ComplexityItemDiff $itemDiff): array
    {
        $cogStr = $this->formatComplexityPair(
            $itemDiff->baseline?->cognitive->max,
            $itemDiff->baseline?->cognitive->total,
            $itemDiff->current?->cognitive->max,
            $itemDiff->current?->cognitive->total,
        );
        $cycStr = $this->formatComplexityPair(
            $itemDiff->baseline?->cyclomatic->max,
            $itemDiff->baseline?->cyclomatic->total,
            $itemDiff->current?->cyclomatic->max,
            $itemDiff->current?->cyclomatic->total,
        );

        $direction = $this->resolveComplexityDirection($itemDiff);
        $deltaStr = $this->formatComplexityDelta($itemDiff, $direction === 0);

        return [
            $this->formatChangeStatus($itemDiff->type, $direction),
            $itemDiff->name,
            $cogStr,
            $cycStr,
            $deltaStr,
        ];
    }

    private function formatComplexityPair(?int $baseMax, ?int $baseTotal, ?int $currMax, ?int $currTotal): string
    {
        if ($currMax !== null && $currTotal !== null) {
            return sprintf('%d/%d', $currMax, $currTotal);
        }

        return sprintf('was %d/%d', $baseMax ?? 0, $baseTotal ?? 0);
    }

    private function resolveComplexityDirection(ComplexityItemDiff $itemDiff): int
    {
        if ($itemDiff->cognitiveMaxDelta === 0 && $itemDiff->cyclomaticMaxDelta === 0 && $itemDiff->cognitiveTotalDelta === 0) {
            return 0;
        }

        $isWorse = $itemDiff->cognitiveMaxDelta > 0
            || ($itemDiff->cognitiveMaxDelta === 0 && ($itemDiff->cyclomaticMaxDelta > 0 || $itemDiff->cognitiveTotalDelta > 0));

        return $isWorse ? -1 : 1;
    }

    private function formatComplexityDelta(ComplexityItemDiff $itemDiff, bool $isUnchanged): string
    {
        return match ($itemDiff->type) {
            ItemChangeType::Added => '<fg=green>new</>',
            ItemChangeType::Removed => '<fg=yellow>removed</>',
            ItemChangeType::Modified => match (true) {
                $isUnchanged => '<fg=gray>unchanged</>',
                $itemDiff->cognitiveMaxDelta !== 0 => $this->formatColoredIntDelta($itemDiff->cognitiveMaxDelta, lowerIsBetter: true),
                $itemDiff->cognitiveTotalDelta !== 0 => 'tot ' . $this->formatColoredIntDelta($itemDiff->cognitiveTotalDelta, lowerIsBetter: true),
                default => 'cyc ' . $this->formatColoredIntDelta($itemDiff->cyclomaticMaxDelta, lowerIsBetter: true),
            },
        };
    }

    private function renderTypes(TypeCoverageDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $mixedSuffix = $this->formatMixedSuffix($project->mixed, $diff->projectMixedDelta);

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> <options=bold>%.2f%%</> (%d/%d declarations%s) — <comment>no baseline note found</comment>',
                $project->percentage,
                $project->typed,
                $project->total,
                $mixedSuffix,
            ));

            return;
        }

        $percentageDelta = $diff->projectPercentageDelta ?? 0.0;
        if ($percentageDelta === 0.0) {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> <options=bold>%.2f%%</> (<fg=gray>unchanged</> vs %s | %d/%d declarations%s)',
                $project->percentage,
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->typed,
                $project->total,
                $mixedSuffix,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs %s | %d/%d declarations%s)',
                $diff->baseline->project->percentage,
                $project->percentage,
                $this->formatColoredPercentDelta($percentageDelta),
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->typed,
                $project->total,
                $mixedSuffix,
            ));
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level type coverage changes.');

            return;
        }

        $this->renderTypesTable($diff->changedItems, $output);
    }

    /**
     * @param array<string, TypeCoverageItemDiff> $changedItems
     */
    private function renderTypesTable(array $changedItems, OutputInterface $output): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta', 'Declarations']);

        foreach ($changedItems as $itemDiff) {
            $declStr = $this->formatCountRatio(
                $itemDiff->type,
                $itemDiff->percentageDelta,
                $itemDiff->baseline?->typed,
                $itemDiff->baseline?->total,
                $itemDiff->current?->typed,
                $itemDiff->current?->total,
            ) . $this->formatItemMixedSuffix($itemDiff);

            $table->addRow([
                $this->formatChangeStatus($itemDiff->type, $this->resolveTypesDirection($itemDiff)),
                $itemDiff->name,
                $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A',
                $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A',
                $this->formatTypeItemDelta($itemDiff),
                $declStr,
            ]);
        }

        $table->render();
    }

    private function formatMixedSuffix(?int $mixed, ?int $mixedDelta = null): string
    {
        $mixedCount = $mixed ?? 0;
        if ($mixedCount === 0 && ($mixedDelta ?? 0) === 0) {
            return '';
        }

        if ($mixedDelta !== null && $mixedDelta !== 0) {
            return sprintf(' | %d mixed (%s)', $mixedCount, $this->formatColoredIntDelta($mixedDelta, lowerIsBetter: true));
        }

        return sprintf(' | %d mixed', $mixedCount);
    }

    private function resolveTypesDirection(TypeCoverageItemDiff $itemDiff): int
    {
        if ($itemDiff->percentageDelta !== 0.0) {
            return $itemDiff->percentageDelta <=> 0.0;
        }

        if ($itemDiff->mixedDelta !== null && $itemDiff->mixedDelta !== 0) {
            return $itemDiff->mixedDelta < 0 ? 1 : -1;
        }

        return 0;
    }

    private function formatTypeItemDelta(TypeCoverageItemDiff $itemDiff): string
    {
        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
            && $itemDiff->mixedDelta !== null
            && $itemDiff->mixedDelta !== 0
        ) {
            return 'mixed ' . $this->formatColoredIntDelta($itemDiff->mixedDelta, lowerIsBetter: true);
        }

        return $this->formatItemPercentDelta($itemDiff->type, $itemDiff->percentageDelta);
    }

    private function formatItemMixedSuffix(TypeCoverageItemDiff $itemDiff): string
    {
        if ($itemDiff->type === ItemChangeType::Modified && $itemDiff->mixedDelta !== null && $itemDiff->mixedDelta !== 0) {
            return sprintf(' (%d→%d mixed)', $itemDiff->baseline->mixed ?? 0, $itemDiff->current->mixed ?? 0);
        }

        $mixed = $itemDiff->type === ItemChangeType::Removed
            ? $itemDiff->baseline?->mixed
            : $itemDiff->current?->mixed;

        return ($mixed ?? 0) > 0 ? sprintf(' (%d mixed)', $mixed) : '';
    }

    private function formatCoverageCrapSuffix(?float $maxCrap, ?int $hotspots): string
    {
        if ($maxCrap === null) {
            return '';
        }

        $hotspotsSuffix = ($hotspots ?? 0) > 0 ? sprintf(' (%d hotspots)', $hotspots) : '';

        return sprintf(' | Max CRAP %.2f%s', $maxCrap, $hotspotsSuffix);
    }

    private function formatBaselineReference(?string $baselineCommit, int $commitsBehind): string
    {
        $shortCommit = $baselineCommit !== null ? substr($baselineCommit, 0, 7) : 'unknown';
        $behindNote = $commitsBehind > 0
            ? sprintf(' (%d commit%s behind target)', $commitsBehind, $commitsBehind === 1 ? '' : 's')
            : '';

        return sprintf('<comment>%s</comment>%s', $shortCommit, $behindNote);
    }

    private function formatCountRatio(
        ItemChangeType $type,
        float $percentageDelta,
        ?int $baseCount,
        ?int $baseTotal,
        ?int $currCount,
        ?int $currTotal,
    ): string {
        if ($currCount === null || $currTotal === null) {
            return sprintf('was %d/%d', $baseCount ?? 0, $baseTotal ?? 0);
        }

        if (
            $type === ItemChangeType::Modified
            && $percentageDelta === 0.0
            && $baseCount !== null
            && $baseTotal !== null
            && ($baseCount !== $currCount || $baseTotal !== $currTotal)
        ) {
            return sprintf('%d/%d → %d/%d', $baseCount, $baseTotal, $currCount, $currTotal);
        }

        return sprintf('%d/%d', $currCount, $currTotal);
    }

    private function formatChangeStatus(ItemChangeType $type, int $direction, bool $isWarning = false): string
    {
        return match ($type) {
            ItemChangeType::Added => $isWarning ? '<fg=yellow>NEW (LOW)</>' : '<fg=green>NEW</>',
            ItemChangeType::Removed => '<fg=yellow>REMOVED</>',
            ItemChangeType::Modified => match (true) {
                $direction < 0 => '<fg=red>CHANGED</>',
                $direction > 0 => '<fg=green>CHANGED</>',
                default => '<fg=gray>UNCHANGED</>',
            },
        };
    }

    private function formatItemPercentDelta(ItemChangeType $type, float $delta, bool $isWarning = false): string
    {
        return match ($type) {
            ItemChangeType::Added => $isWarning ? '<fg=yellow>low</>' : '<fg=green>new</>',
            ItemChangeType::Removed => '<fg=yellow>removed</>',
            ItemChangeType::Modified => $this->formatColoredPercentDelta($delta),
        };
    }

    private function formatColoredPercentDelta(float $delta): string
    {
        if ($delta > 0.0) {
            return sprintf('<fg=green>+%.2f%%</>', $delta);
        }

        if ($delta < 0.0) {
            return sprintf('<fg=red>%.2f%%</>', $delta);
        }

        return '<fg=gray>unchanged</>';
    }

    private function formatFlatMaxComplexityDelta(float $avgDelta, int $hotspotsDelta = 0): string
    {
        $parts = [];
        if ($avgDelta !== 0.0) {
            $parts[] = 'avg ' . $this->formatColoredFloatDelta($avgDelta, lowerIsBetter: true);
        }
        if ($hotspotsDelta !== 0) {
            $parts[] = 'hotspots ' . $this->formatColoredIntDelta($hotspotsDelta, lowerIsBetter: true);
        }

        return implode(', ', $parts);
    }

    private function formatColoredFloatDelta(float $delta, bool $lowerIsBetter = false): string
    {
        $isGood = $lowerIsBetter ? $delta < 0.0 : $delta > 0.0;
        $color = $isGood ? 'green' : 'red';
        $sign = $delta > 0.0 ? '+' : '';

        return sprintf('<fg=%s>%s%.2f</>', $color, $sign, $delta);
    }

    private function formatColoredIntDelta(int $delta, bool $lowerIsBetter = false): string
    {
        $isGood = $lowerIsBetter ? $delta < 0 : $delta > 0;
        $color = $isGood ? 'green' : 'red';
        $sign = $delta > 0 ? '+' : '';

        return sprintf('<fg=%s>%s%d</>', $color, $sign, $delta);
    }
}
