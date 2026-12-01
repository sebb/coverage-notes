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
                '<info>Coverage:</info> <options=bold>%.2f%%</> (%d/%d statements%s) — <comment>no baseline note found</comment>',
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
                '<info>Overall Coverage:</info> <options=bold>%.2f%%</> (<fg=gray>unchanged</> vs %s | %d/%d statements%s)',
                $project->percentage,
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->covered,
                $project->statements,
                $crapSuffix,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Overall Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs %s | %d/%d statements%s)',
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

        foreach ($changedItems as $itemDiff) {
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

        $cognitiveMaxDelta = $diff->cognitiveMaxDelta ?? 0;
        if ($cognitiveMaxDelta === 0) {
            $output->writeln(sprintf(
                '<info>Cognitive Complexity:</info> max <options=bold>%d</> (<fg=gray>unchanged</> vs %s | avg %.2f, %d hotspots)',
                $project->cognitive->max,
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Cognitive Complexity:</info> max %d ➔ <options=bold>%d</> (%s vs %s | avg %.2f, %d hotspots)',
                $diff->baseline->project->cognitive->max,
                $project->cognitive->max,
                $this->formatColoredIntDelta($cognitiveMaxDelta, lowerIsBetter: true),
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
            ));
        }

        $cyclomaticMaxDelta = $diff->cyclomaticMaxDelta ?? 0;
        if ($cyclomaticMaxDelta === 0) {
            $output->writeln(sprintf(
                '<info>Cyclomatic Complexity:</info> max <options=bold>%d</> (<fg=gray>unchanged</> | avg %.2f, %d methods)',
                $project->cyclomatic->max,
                $project->cyclomatic->avg,
                $project->methods,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Cyclomatic Complexity:</info> max %d ➔ <options=bold>%d</> (%s | avg %.2f, %d methods)',
                $diff->baseline->project->cyclomatic->max,
                $project->cyclomatic->max,
                $this->formatColoredIntDelta($cyclomaticMaxDelta, lowerIsBetter: true),
                $project->cyclomatic->avg,
                $project->methods,
            ));
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level complexity changes.');

            return;
        }

        $this->renderComplexityTable($diff->changedItems, $output);
    }

    /**
     * @param array<string, ComplexityItemDiff> $changedItems
     */
    private function renderComplexityTable(array $changedItems, OutputInterface $output): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Cognitive (Max/Tot)', 'Cyclomatic (Max/Tot)', 'Max Δ']);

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
            ItemChangeType::Modified => $isUnchanged
                ? '<fg=gray>unchanged</>'
                : $this->formatColoredIntDelta($itemDiff->cognitiveMaxDelta, lowerIsBetter: true),
        };
    }

    private function renderTypes(TypeCoverageDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> <options=bold>%.2f%%</> (%d/%d declarations) — <comment>no baseline note found</comment>',
                $project->percentage,
                $project->typed,
                $project->total,
            ));

            return;
        }

        $percentageDelta = $diff->projectPercentageDelta ?? 0.0;
        if ($percentageDelta === 0.0) {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> <options=bold>%.2f%%</> (<fg=gray>unchanged</> vs %s | %d/%d declarations)',
                $project->percentage,
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->typed,
                $project->total,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Type Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs %s | %d/%d declarations)',
                $diff->baseline->project->percentage,
                $project->percentage,
                $this->formatColoredPercentDelta($percentageDelta),
                $this->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget),
                $project->typed,
                $project->total,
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
            );

            $table->addRow([
                $this->formatChangeStatus($itemDiff->type, $itemDiff->percentageDelta <=> 0.0),
                $itemDiff->name,
                $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A',
                $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A',
                $this->formatItemPercentDelta($itemDiff->type, $itemDiff->percentageDelta),
                $declStr,
            ]);
        }

        $table->render();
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

    private function formatColoredIntDelta(int $delta, bool $lowerIsBetter = false): string
    {
        if ($delta === 0) {
            return '<fg=gray>0</>';
        }

        $isGood = $lowerIsBetter ? $delta < 0 : $delta > 0;
        $color = $isGood ? 'green' : 'red';
        $sign = $delta > 0 ? '+' : '';

        return sprintf('<fg=%s>%s%d</>', $color, $sign, $delta);
    }
}
