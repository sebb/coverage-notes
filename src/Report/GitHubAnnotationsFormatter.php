<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Snapshot\SourceMetadata;

final readonly class GitHubAnnotationsFormatter
{
    public const int MAX_ANNOTATIONS_PER_LEVEL = 10;

    public function __construct(
        private CodeQualityFindingCollector $collector,
    ) {
    }

    public static function escapeData(string $value): string
    {
        return strtr($value, [
            '%' => '%25',
            "\r" => '%0D',
            "\n" => '%0A',
        ]);
    }

    public static function escapeProperty(string $value): string
    {
        return strtr($value, [
            '%' => '%25',
            "\r" => '%0D',
            "\n" => '%0A',
            ':' => '%3A',
            ',' => '%2C',
        ]);
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): GitHubAnnotationsReport
    {
        $collection = $this->collector->collect($diff, $newFileCoverageThreshold);
        $eligible = $this->filterEligibleFindings($collection->findings, $diff);
        $prioritized = $this->prioritizeFindings($eligible);

        $allErrors = [];
        $allWarnings = [];
        foreach ($prioritized as $finding) {
            if ($this->isErrorSeverity($finding->severity)) {
                $allErrors[] = $finding;
            } else {
                $allWarnings[] = $finding;
            }
        }

        $emittedErrors = array_slice($allErrors, 0, self::MAX_ANNOTATIONS_PER_LEVEL);
        $emittedWarnings = array_slice($allWarnings, 0, self::MAX_ANNOTATIONS_PER_LEVEL);
        $omittedErrors = count($allErrors) - count($emittedErrors);
        $omittedWarnings = count($allWarnings) - count($emittedWarnings);

        $lines = [
            ...array_map(fn (CodeQualityFinding $f): string => $this->formatAnnotationLine('error', $f), $emittedErrors),
            ...array_map(fn (CodeQualityFinding $f): string => $this->formatAnnotationLine('warning', $f), $emittedWarnings),
        ];

        $truncationNotice = $this->buildTruncationNotice(count($allErrors), $omittedErrors, count($allWarnings), $omittedWarnings);
        if ($truncationNotice !== null) {
            $lines[] = $truncationNotice;
        }

        return new GitHubAnnotationsReport(
            lines: $lines,
            skippedNonRelativePaths: $collection->skippedNonRelativePaths,
            omittedErrors: $omittedErrors,
            omittedWarnings: $omittedWarnings,
        );
    }

    /**
     * @param list<CodeQualityFinding> $findings
     *
     * @return list<CodeQualityFinding>
     */
    private function filterEligibleFindings(array $findings, QualityDiff $diff): array
    {
        if (!$this->hasBaseline($diff)) {
            return $findings;
        }

        $changedItemKeys = [];
        $changedPaths = [];

        $this->collectSectionChangedTargets($diff->coverage->changedItems ?? [], $diff->metadata, $changedItemKeys, $changedPaths);
        $this->collectSectionChangedTargets($diff->complexity->changedItems ?? [], $diff->metadata, $changedItemKeys, $changedPaths);
        $this->collectSectionChangedTargets($diff->types->changedItems ?? [], $diff->metadata, $changedItemKeys, $changedPaths);

        return array_values(array_filter(
            $findings,
            static fn (CodeQualityFinding $finding): bool => $finding->scope === CodeQualityFindingScope::DiffRegression
                || ($finding->itemKey !== null && isset($changedItemKeys[$finding->itemKey]))
                || isset($changedPaths[$finding->path]),
        ));
    }

    private function hasBaseline(QualityDiff $diff): bool
    {
        return $diff->coverage?->baseline !== null
            || $diff->complexity?->baseline !== null
            || $diff->types?->baseline !== null;
    }

    /**
     * @param array<string, ItemDiff|ComplexityItemDiff|TypeCoverageItemDiff> $changedItems
     * @param array<string, true>                                             $changedItemKeys
     * @param array<string, true>                                             $changedPaths
     */
    private function collectSectionChangedTargets(
        array $changedItems,
        SourceMetadata $metadata,
        array &$changedItemKeys,
        array &$changedPaths,
    ): void {
        foreach ($changedItems as $itemDiff) {
            if ($itemDiff->type === ItemChangeType::Removed) {
                continue;
            }

            $changedItemKeys[$itemDiff->name] = true;
            $location = $metadata->resolveLocation($itemDiff->name);
            if ($location === null) {
                continue;
            }

            $normalizedPath = CodeQualityFindingCollector::normalizeRepositoryPath($location->path);
            if ($normalizedPath !== null) {
                $changedPaths[$normalizedPath] = true;
            }
        }
    }

    /**
     * @param list<CodeQualityFinding> $findings
     *
     * @return list<CodeQualityFinding>
     */
    private function prioritizeFindings(array $findings): array
    {
        usort($findings, static fn (CodeQualityFinding $a, CodeQualityFinding $b): int => [
            $b->severity->rank(),
            $a->scope === CodeQualityFindingScope::DiffRegression ? 0 : 1,
            $a->path,
            $a->line,
            $a->checkName,
            $a->fingerprint,
        ] <=> [
            $a->severity->rank(),
            $b->scope === CodeQualityFindingScope::DiffRegression ? 0 : 1,
            $b->path,
            $b->line,
            $b->checkName,
            $b->fingerprint,
        ]);

        return $findings;
    }

    private function isErrorSeverity(CodeQualitySeverity $severity): bool
    {
        return $severity === CodeQualitySeverity::Critical || $severity === CodeQualitySeverity::Blocker;
    }

    private function formatAnnotationLine(string $level, CodeQualityFinding $finding): string
    {
        return sprintf(
            '::%s file=%s,line=%d,title=%s::%s',
            $level,
            self::escapeProperty($finding->path),
            $finding->line,
            self::escapeProperty($finding->title),
            self::escapeData($finding->description),
        );
    }

    private function buildTruncationNotice(int $totalErrors, int $omittedErrors, int $totalWarnings, int $omittedWarnings): ?string
    {
        if ($omittedErrors === 0 && $omittedWarnings === 0) {
            return null;
        }

        $parts = [];
        if ($omittedErrors > 0) {
            $parts[] = sprintf('%d of %d error(s)', self::MAX_ANNOTATIONS_PER_LEVEL, $totalErrors);
        }
        if ($omittedWarnings > 0) {
            $parts[] = sprintf('%d of %d warning(s)', self::MAX_ANNOTATIONS_PER_LEVEL, $totalWarnings);
        }

        $message = sprintf(
            'Showing %s due to GitHub Actions per-step annotation limit (%d per level). See the job summary or console output for all findings.',
            implode(' and ', $parts),
            self::MAX_ANNOTATIONS_PER_LEVEL,
        );

        return sprintf('::notice title=Quality Notes::%s', self::escapeData($message));
    }
}
