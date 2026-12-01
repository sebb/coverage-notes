<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Snapshot\MethodHotspot;

/**
 * @phpstan-type CodeQualityFinding array{
 *     description: string,
 *     check_name: string,
 *     fingerprint: string,
 *     severity: string,
 *     location: array{path: string, lines: array{begin: int}}
 * }
 */
final readonly class GitLabCodeQualityFormatter
{
    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0, int &$skippedNonRelativePaths = 0): string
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

        usort($findings, static fn (array $a, array $b): int => [
            $a['location']['path'],
            $a['location']['lines']['begin'],
            $a['check_name'],
            $a['fingerprint'],
        ] <=> [
            $b['location']['path'],
            $b['location']['lines']['begin'],
            $b['check_name'],
            $b['fingerprint'],
        ]);

        return json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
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
            $path = $this->normalizeRepositoryPath($hotspot->path);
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
                severity: $value >= 30 ? 'critical' : 'major',
                path: $path,
                line: $hotspot->line,
                seed: sprintf('%s|%s|%s|%s', $checkName, $path, $hotspot->itemKey, $hotspot->methodName),
                seedCounts: $seedCounts,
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
            $path = $this->normalizeRepositoryPath($hotspot->path);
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
                severity: $hotspot->value >= 60.0 ? 'critical' : 'major',
                path: $path,
                line: $hotspot->line,
                seed: sprintf('%s|%s|%s|%s', $checkName, $path, $hotspot->itemKey, $hotspot->methodName),
                seedCounts: $seedCounts,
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

            $path = $this->normalizeRepositoryPath($location->path);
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
     *
     * @return CodeQualityFinding
     */
    private function buildCoverageFinding(
        ItemDiff $itemDiff,
        string $path,
        int $line,
        float $newFileCoverageThreshold,
        array &$seedCounts,
    ): array {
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
                severity: $itemDiff->current->percentage <= 0.0 ? 'major' : 'minor',
                path: $path,
                line: $line,
                seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
                seedCounts: $seedCounts,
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
            severity: abs($itemDiff->percentageDelta) >= 10.0 ? 'major' : 'minor',
            path: $path,
            line: $line,
            seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
            seedCounts: $seedCounts,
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
        $checkName = 'quality-notes/type-coverage-regression';

        foreach ($diff->types->changedItems as $itemDiff) {
            if ($itemDiff->type !== ItemChangeType::Modified || $itemDiff->percentageDelta >= 0.0) {
                continue;
            }

            $location = $diff->metadata->resolveLocation($itemDiff->name);
            if ($location === null) {
                continue;
            }

            $path = $this->normalizeRepositoryPath($location->path);
            if ($path === null) {
                ++$skippedNonRelativePaths;
                continue;
            }

            $findings[] = $this->buildFinding(
                description: sprintf(
                    'Type coverage for %s dropped by %.2f%% (from %.2f%% to %.2f%%).',
                    $itemDiff->name,
                    abs($itemDiff->percentageDelta),
                    $itemDiff->baseline->percentage ?? 0.0,
                    $itemDiff->current->percentage ?? 0.0,
                ),
                checkName: $checkName,
                severity: abs($itemDiff->percentageDelta) >= 10.0 ? 'major' : 'minor',
                path: $path,
                line: $location->line,
                seed: sprintf('%s|%s|%s', $checkName, $path, $itemDiff->name),
                seedCounts: $seedCounts,
            );
        }

        return $findings;
    }

    /**
     * @param array<string, int> $seedCounts
     *
     * @return CodeQualityFinding
     */
    private function buildFinding(
        string $description,
        string $checkName,
        string $severity,
        string $path,
        int $line,
        string $seed,
        array &$seedCounts,
    ): array {
        $count = ($seedCounts[$seed] ?? 0) + 1;
        $seedCounts[$seed] = $count;
        $uniqueSeed = $count > 1 ? sprintf('%s#%d', $seed, $count) : $seed;

        return [
            'description' => $description,
            'check_name' => $checkName,
            'fingerprint' => hash('sha256', $uniqueSeed),
            'severity' => $severity,
            'location' => [
                'path' => $path,
                'lines' => [
                    'begin' => max(1, $line),
                ],
            ],
        ];
    }

    private function formatMethodSymbol(MethodHotspot $hotspot): string
    {
        return $hotspot->itemKey === $hotspot->path
            ? $hotspot->methodName . '()'
            : sprintf('%s::%s()', $hotspot->itemKey, $hotspot->methodName);
    }

    private function normalizeRepositoryPath(string $path): ?string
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
}
