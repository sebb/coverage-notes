<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class ConsoleFormatter
{
    public function render(QualityDiff $diff, OutputInterface $output, int $commitsBehind = 0): void
    {
        $hasPreviousSection = false;

        if ($diff->coverage !== null) {
            $this->renderCoverage($diff->coverage, $output, $commitsBehind);
            $hasPreviousSection = true;
        }

        if ($diff->complexity !== null) {
            if ($hasPreviousSection) {
                $output->writeln('');
            }
            $this->renderComplexity($diff->complexity, $output, $commitsBehind);
            $hasPreviousSection = true;
        }

        if ($diff->types !== null) {
            if ($hasPreviousSection) {
                $output->writeln('');
            }
            $this->renderTypes($diff->types, $output, $commitsBehind);
        }
    }

    private function renderCoverage(CoverageDiff $diff, OutputInterface $output, int $commitsBehind): void
    {
        $project = $diff->current->project;
        $crapSuffix = '';
        if ($project->maxCrap !== null) {
            $crapSuffix = sprintf(' | Max CRAP %.2f', $project->maxCrap);
            if (($project->crapHotspots ?? 0) > 0) {
                $crapSuffix .= sprintf(' (%d hotspots)', $project->crapHotspots);
            }
        }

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

        $shortCommit = $diff->baselineCommit !== null ? substr($diff->baselineCommit, 0, 7) : 'unknown';
        $effectiveBehind = $commitsBehind > 0 ? $commitsBehind : $diff->commitsBehindTarget;
        $behindNote = $effectiveBehind > 0 ? sprintf(' (%d commit%s behind target)', $effectiveBehind, $effectiveBehind === 1 ? '' : 's') : '';
        $deltaFormatted = $this->formatColoredPercentDelta($diff->projectPercentageDelta ?? 0.0);

        $output->writeln(sprintf(
            '<info>Overall Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs <comment>%s</comment>%s | %d/%d statements%s)',
            $diff->baseline->project->percentage,
            $project->percentage,
            $deltaFormatted,
            $shortCommit,
            $behindNote,
            $project->covered,
            $project->statements,
            $crapSuffix,
        ));

        if ($diff->changedItems === []) {
            $output->writeln('No item-level coverage changes.');

            return;
        }

        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta', 'Statements']);

        foreach ($diff->changedItems as $itemDiff) {
            $statusLabel = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>NEW</>',
                ItemChangeType::Removed => '<fg=yellow>REMOVED</>',
                ItemChangeType::Modified => $itemDiff->percentageDelta >= 0.0
                    ? '<fg=green>CHANGED</>'
                    : '<fg=red>CHANGED</>',
            };

            $baseStr = $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A';
            $currStr = $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A';
            $deltaStr = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>new</>',
                ItemChangeType::Removed => '<fg=yellow>removed</>',
                ItemChangeType::Modified => $this->formatColoredPercentDelta($itemDiff->percentageDelta),
            };
            $stmtsStr = $itemDiff->current !== null
                ? sprintf('%d/%d', $itemDiff->current->covered, $itemDiff->current->statements)
                : sprintf('was %d/%d', $itemDiff->baseline->covered ?? 0, $itemDiff->baseline->statements ?? 0);

            $table->addRow([
                $statusLabel,
                $itemDiff->name,
                $baseStr,
                $currStr,
                $deltaStr,
                $stmtsStr,
            ]);
        }

        $table->render();
    }

    private function renderComplexity(ComplexityDiff $diff, OutputInterface $output, int $commitsBehind): void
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

        $shortCommit = $diff->baselineCommit !== null ? substr($diff->baselineCommit, 0, 7) : 'unknown';
        $effectiveBehind = $commitsBehind > 0 ? $commitsBehind : $diff->commitsBehindTarget;
        $behindNote = $effectiveBehind > 0 ? sprintf(' (%d commit%s behind target)', $effectiveBehind, $effectiveBehind === 1 ? '' : 's') : '';

        $output->writeln(sprintf(
            '<info>Cognitive Complexity:</info> max %d ➔ <options=bold>%d</> (%s vs <comment>%s</comment>%s | avg %.2f, %d hotspots)',
            $diff->baseline->project->cognitive->max,
            $project->cognitive->max,
            $this->formatColoredIntDelta($diff->cognitiveMaxDelta ?? 0, lowerIsBetter: true),
            $shortCommit,
            $behindNote,
            $project->cognitive->avg,
            $project->cognitive->hotspots ?? 0,
        ));

        $output->writeln(sprintf(
            '<info>Cyclomatic Complexity:</info> max %d ➔ <options=bold>%d</> (%s | avg %.2f, %d methods)',
            $diff->baseline->project->cyclomatic->max,
            $project->cyclomatic->max,
            $this->formatColoredIntDelta($diff->cyclomaticMaxDelta ?? 0, lowerIsBetter: true),
            $project->cyclomatic->avg,
            $project->methods,
        ));

        if ($diff->changedItems === []) {
            $output->writeln('No item-level complexity changes.');

            return;
        }

        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Cognitive (Max/Tot)', 'Cyclomatic (Max/Tot)', 'Max Δ']);

        foreach ($diff->changedItems as $itemDiff) {
            $statusLabel = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>NEW</>',
                ItemChangeType::Removed => '<fg=yellow>REMOVED</>',
                ItemChangeType::Modified => $itemDiff->cognitiveMaxDelta > 0 || $itemDiff->cyclomaticMaxDelta > 0
                    ? '<fg=red>CHANGED</>'
                    : '<fg=green>CHANGED</>',
            };

            $cogStr = $itemDiff->current !== null
                ? sprintf('%d/%d', $itemDiff->current->cognitive->max, $itemDiff->current->cognitive->total)
                : sprintf('was %d/%d', $itemDiff->baseline->cognitive->max ?? 0, $itemDiff->baseline->cognitive->total ?? 0);
            $cycStr = $itemDiff->current !== null
                ? sprintf('%d/%d', $itemDiff->current->cyclomatic->max, $itemDiff->current->cyclomatic->total)
                : sprintf('was %d/%d', $itemDiff->baseline->cyclomatic->max ?? 0, $itemDiff->baseline->cyclomatic->total ?? 0);
            $deltaStr = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>new</>',
                ItemChangeType::Removed => '<fg=yellow>removed</>',
                ItemChangeType::Modified => $this->formatColoredIntDelta($itemDiff->cognitiveMaxDelta, lowerIsBetter: true),
            };

            $table->addRow([
                $statusLabel,
                $itemDiff->name,
                $cogStr,
                $cycStr,
                $deltaStr,
            ]);
        }

        $table->render();
    }

    private function renderTypes(TypeCoverageDiff $diff, OutputInterface $output, int $commitsBehind): void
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

        $shortCommit = $diff->baselineCommit !== null ? substr($diff->baselineCommit, 0, 7) : 'unknown';
        $effectiveBehind = $commitsBehind > 0 ? $commitsBehind : $diff->commitsBehindTarget;
        $behindNote = $effectiveBehind > 0 ? sprintf(' (%d commit%s behind target)', $effectiveBehind, $effectiveBehind === 1 ? '' : 's') : '';

        $output->writeln(sprintf(
            '<info>Type Coverage:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs <comment>%s</comment>%s | %d/%d declarations)',
            $diff->baseline->project->percentage,
            $project->percentage,
            $this->formatColoredPercentDelta($diff->projectPercentageDelta ?? 0.0),
            $shortCommit,
            $behindNote,
            $project->typed,
            $project->total,
        ));

        if ($diff->changedItems === []) {
            $output->writeln('No item-level type coverage changes.');

            return;
        }

        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta', 'Declarations']);

        foreach ($diff->changedItems as $itemDiff) {
            $statusLabel = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>NEW</>',
                ItemChangeType::Removed => '<fg=yellow>REMOVED</>',
                ItemChangeType::Modified => $itemDiff->percentageDelta >= 0.0
                    ? '<fg=green>CHANGED</>'
                    : '<fg=red>CHANGED</>',
            };

            $baseStr = $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A';
            $currStr = $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A';
            $deltaStr = match ($itemDiff->type) {
                ItemChangeType::Added => '<fg=green>new</>',
                ItemChangeType::Removed => '<fg=yellow>removed</>',
                ItemChangeType::Modified => $this->formatColoredPercentDelta($itemDiff->percentageDelta),
            };
            $declStr = $itemDiff->current !== null
                ? sprintf('%d/%d', $itemDiff->current->typed, $itemDiff->current->total)
                : sprintf('was %d/%d', $itemDiff->baseline->typed ?? 0, $itemDiff->baseline->total ?? 0);

            $table->addRow([
                $statusLabel,
                $itemDiff->name,
                $baseStr,
                $currStr,
                $deltaStr,
                $declStr,
            ]);
        }

        $table->render();
    }

    private function formatColoredPercentDelta(float $delta): string
    {
        if ($delta > 0.0) {
            return sprintf('<fg=green>+%.2f%%</>', $delta);
        }

        if ($delta < 0.0) {
            return sprintf('<fg=red>%.2f%%</>', $delta);
        }

        return '<fg=gray>0.00%</>';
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
