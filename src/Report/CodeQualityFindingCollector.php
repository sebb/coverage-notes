<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Snapshot\MethodHotspot;

final readonly class CodeQualityFindingCollector
{
    public function collect(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): CodeQualityFindingCollection
    {
        $skippedNonRelativePaths = 0;

        /** @var array<string, int> $seedCounts */
        $seedCounts = [];

        $findings = [
            ...$this->collectCognitiveHotspots($diff, $seedCounts, $skippedNonRelativePaths),
            ...$this->collectCrapHotspots($diff, $seedCounts, $skippedNonRelativePaths),
            ...$this->collectCoverageFindings($diff, $newFileCoverageThreshold, $seedCounts, $skippedNonRelativePaths),
            ...$this->collectTypeCoverageFindings($diff, $seedCounts, $skippedNonRelativePaths),
        ];

        usort($findings, static fn (CodeQualityFinding $a, CodeQualityFinding $b): int => [
            $a->path,
            $a->line,
            $a->checkName,
            $a->fingerprint,
        ] <=> [
            $b->path,
            $b->line,
            $b->checkName,
            $b->fingerprint,
        ]);

        return new CodeQualityFindingCollection(
            findings: $findings,
            skippedNonRelativePaths: $skippedNonRelativePaths,
        );
    }

    public static function normalizeRepositoryPath(string $path): ?string
    {
        $normalized = str_replace('\\', '/', trim($path));
        while (str_starts_with($normalized, './')) {
            $normalized = substr($normalized, 2);
        }

        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[a-zA-Z]:/', $normalized) === 1
            || in_array('..', explode('/', $normalized), true)
        ) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return list<CodeQualityFinding>
     */
    private function collectCognitiveHotspots(QualityDiff $diff, array &$seedCounts, int &$skippedNonRelativePaths): array
    {
        if ($diff->complexity === null) {
            return [];
        }

        $findings = [];
        $checkName = 'quality-notes/cognitive-complexity-hotspot';

        foreach ($diff->metadata->cognitiveHotspots as $hotspot) {
            $path = self::normalizeRepositoryPath($hotspot->path);
            if ($path === null) {
                ++$skippedNonRelativePaths;
                continue;
            }

            $value = (int) round($hotspot->value);
            $findings[] = $this->buildFinding(
                description: sprintf(
                    'Cognitive complexity of %s is %d (hotspot threshold: %d).',
                    $this->formatMethodSymbol($hotspot),
                    $value,
                    ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD,
                ),
                checkName: $checkName,
                severity: $value >= 30 ? CodeQualitySeverity::Critical : CodeQualitySeverity::Major,
                path: $path,
                line: $hotspot->line,
                seed: sprintf('%s|%s|%s|%s', $checkName, $path, $hotspot->itemKey, $hotspot->methodName),
                seedCounts: $seedCounts,
                title: 'Cognitive complexity hotspot',
                scope: CodeQualityFindingScope::Hotspot,
                itemKey: $hotspot->itemKey,
            );
        }

        return $findings;
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return list<CodeQualityFinding>
     */
    private function collectCrapHotspots(QualityDiff $diff, array &$seedCounts, int &$skippedNonRelativePaths): array
    {
        if ($diff->coverage === null) {
            return [];
        }

        $findings = [];
        $checkName = 'quality-notes/crap-hotspot';

        foreach ($diff->metadata->crapHotspots as $hotspot) {
            $path = self::normalizeRepositoryPath($hotspot->path);
            if ($path === null) {
                ++$skippedNonRelativePaths;
                continue;
            }

            $findings[] = $this->buildFinding(
                description: sprintf(
                    'CRAP index of %s is %.2f (hotspot threshold: %.0f).',
                    $this->formatMethodSymbol($hotspot),
                    $hotspot->value,
                    ItemMetrics::CRAP_HOTSPOT_THRESHOLD,
                ),
                checkName: $checkName,
                severity: $hotspot->value >= 60.0 ? CodeQualitySeverity::Critical : CodeQualitySeverity::Major,
                path: $path,
                line: $hotspot->line,
                seed: sprintf('%s|%s|%s|%s', $checkName, $path, $hotspot->itemKey, $hotspot->methodName),
                seedCounts: $seedCounts,
                title: 'CRAP index hotspot',
                scope: CodeQualityFindingScope::Hotspot,
                itemKey: $hotspot->itemKey,
            );
        }

        return $findings;
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return list<CodeQualityFinding>
     */
    private function collectCoverageFindings(QualityDiff $diff, float $newFileCoverageThreshold, array &$seedCounts, int &$skippedNonRelativePaths): array
    {
        if ($diff->coverage === null) {
            return [];
        }

        $findings = [];

        foreach ($diff->coverage->changedItems as $itemDiff) {
            if (!$this->shouldReportCoverageItem($itemDiff, $newFileCoverageThreshold)) {
                continue;
            }

            $location = $diff->metadata->resolveLocation($itemDiff->name);
            if ($location === null) {
                continue;
            }

            $path = self::normalizeRepositoryPath($location->path);
            if ($path === null) {
                ++$skippedNonRelativePaths;
                continue;
            }

            $findings[] = $this->buildCoverageFinding($itemDiff, $path, $location->line, $newFileCoverageThreshold, $seedCounts);
        }

        return $findings;
    }

    private function shouldReportCoverageItem(ItemDiff $itemDiff, float $newFileCoverageThreshold): bool
    {
        return ($itemDiff->isNewWithLowCoverage($newFileCoverageThreshold) && $itemDiff->current !== null)
            || ($itemDiff->type === ItemChangeType::Modified && $itemDiff->percentageDelta < 0.0);
    }

    /**
     * @param array<string, int> $seedCounts
     */
    private function buildCoverageFinding(
        ItemDiff $itemDiff,
        string $path,
        int $line,
        float $newFileCoverageThreshold,
        array &$seedCounts,
    ): CodeQualityFinding {
        if ($itemDiff->isNewWithLowCoverage($newFileCoverageThreshold) && $itemDiff->current !== null) {
            $checkName = 'quality-notes/low-new-file-coverage';

            return $this->buildFinding(
                description: sprintf(
                    'New file/class %s has low test coverage: %.2f%% (%d/%d statements).',
                    $itemDiff->name,
                    $itemDiff->current->percentage,
                    $itemDiff->current->covered,
                    $itemDiff->current->statements,
                ),
                checkName: $checkName,
                severity: $itemDiff->current->percentage <= 0.0 ? CodeQualitySeverity::Major : CodeQualitySeverity::Minor,
                path: $path,
                line: $line,
                seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
                seedCounts: $seedCounts,
                title: 'Low new file coverage',
                scope: CodeQualityFindingScope::DiffRegression,
                itemKey: $itemDiff->name,
            );
        }

        $checkName = 'quality-notes/coverage-regression';

        return $this->buildFinding(
            description: sprintf(
                'Test coverage for %s dropped by %.2f%% (from %.2f%% to %.2f%%).',
                $itemDiff->name,
                abs($itemDiff->percentageDelta),
                $itemDiff->baseline->percentage ?? 0.0,
                $itemDiff->current->percentage ?? 0.0,
            ),
            checkName: $checkName,
            severity: abs($itemDiff->percentageDelta) >= 10.0 ? CodeQualitySeverity::Major : CodeQualitySeverity::Minor,
            path: $path,
            line: $line,
            seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
            seedCounts: $seedCounts,
            title: 'Coverage regression',
            scope: CodeQualityFindingScope::DiffRegression,
            itemKey: $itemDiff->name,
        );
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return list<CodeQualityFinding>
     */
    private function collectTypeCoverageFindings(QualityDiff $diff, array &$seedCounts, int &$skippedNonRelativePaths): array
    {
        if ($diff->types === null) {
            return [];
        }

        $findings = [];

        foreach ($diff->types->changedItems as $itemDiff) {
            if ($itemDiff->type !== ItemChangeType::Modified) {
                continue;
            }

            array_push($findings, ...$this->collectModifiedTypeItemFindings($itemDiff, $diff, $seedCounts, $skippedNonRelativePaths));
        }

        return $findings;
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return list<CodeQualityFinding>
     */
    private function collectModifiedTypeItemFindings(
        TypeCoverageItemDiff $itemDiff,
        QualityDiff $diff,
        array &$seedCounts,
        int &$skippedNonRelativePaths,
    ): array {
        $hasPercentageDrop = $itemDiff->percentageDelta < 0.0;
        $hasMixedIncrease = $itemDiff->mixedDelta !== null && $itemDiff->mixedDelta > 0;
        if (!$hasPercentageDrop && !$hasMixedIncrease) {
            return [];
        }

        $location = $diff->metadata->resolveLocation($itemDiff->name);
        if ($location === null) {
            return [];
        }

        $path = self::normalizeRepositoryPath($location->path);
        if ($path === null) {
            ++$skippedNonRelativePaths;

            return [];
        }

        $findings = [];
        if ($hasPercentageDrop) {
            $findings[] = $this->buildTypeCoverageRegressionFinding($itemDiff, $path, $location->line, $seedCounts);
        }

        if ($hasMixedIncrease) {
            $findings[] = $this->buildMixedTypeIncreaseFinding($itemDiff, $path, $location->line, $seedCounts);
        }

        return $findings;
    }

    /**
     * @param array<string, int> $seedCounts
     */
    private function buildTypeCoverageRegressionFinding(
        TypeCoverageItemDiff $itemDiff,
        string $path,
        int $line,
        array &$seedCounts,
    ): CodeQualityFinding {
        $checkName = 'quality-notes/type-coverage-regression';

        return $this->buildFinding(
            description: sprintf(
                'Type coverage for %s dropped by %.2f%% (from %.2f%% to %.2f%%).',
                $itemDiff->name,
                abs($itemDiff->percentageDelta),
                $itemDiff->baseline->percentage ?? 0.0,
                $itemDiff->current->percentage ?? 0.0,
            ),
            checkName: $checkName,
            severity: abs($itemDiff->percentageDelta) >= 10.0 ? CodeQualitySeverity::Major : CodeQualitySeverity::Minor,
            path: $path,
            line: $line,
            seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
            seedCounts: $seedCounts,
            title: 'Type coverage regression',
            scope: CodeQualityFindingScope::DiffRegression,
            itemKey: $itemDiff->name,
        );
    }

    /**
     * @param array<string, int> $seedCounts
     */
    private function buildMixedTypeIncreaseFinding(
        TypeCoverageItemDiff $itemDiff,
        string $path,
        int $line,
        array &$seedCounts,
    ): CodeQualityFinding {
        $mixedDelta = $itemDiff->mixedDelta ?? 0;
        $checkName = 'quality-notes/mixed-type-increase';

        return $this->buildFinding(
            description: sprintf(
                'Mixed type declarations in %s increased by %d (from %d to %d).',
                $itemDiff->name,
                $mixedDelta,
                $itemDiff->baseline->mixed ?? 0,
                $itemDiff->current->mixed ?? 0,
            ),
            checkName: $checkName,
            severity: $mixedDelta >= 5 ? CodeQualitySeverity::Major : CodeQualitySeverity::Minor,
            path: $path,
            line: $line,
            seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
            seedCounts: $seedCounts,
            title: 'Mixed type increase',
            scope: CodeQualityFindingScope::DiffRegression,
            itemKey: $itemDiff->name,
        );
    }

    /**
     * @param array<string, int> $seedCounts
     */
    private function buildFinding(
        string $description,
        string $checkName,
        CodeQualitySeverity $severity,
        string $path,
        int $line,
        string $seed,
        array &$seedCounts,
        string $title,
        CodeQualityFindingScope $scope,
        ?string $itemKey,
    ): CodeQualityFinding {
        $count = ($seedCounts[$seed] ?? 0) + 1;
        $seedCounts[$seed] = $count;
        $uniqueSeed = $count > 1 ? sprintf('%s#%d', $seed, $count) : $seed;

        return new CodeQualityFinding(
            description: $description,
            checkName: $checkName,
            fingerprint: hash('sha256', $uniqueSeed),
            severity: $severity,
            path: $path,
            line: $line,
            title: $title,
            scope: $scope,
            itemKey: $itemKey,
        );
    }

    private function formatMethodSymbol(MethodHotspot $hotspot): string
    {
        return $hotspot->itemKey === $hotspot->path
            ? $hotspot->methodName . '()'
            : sprintf('%s::%s()', $hotspot->itemKey, $hotspot->methodName);
    }
}
