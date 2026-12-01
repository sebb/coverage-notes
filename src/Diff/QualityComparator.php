<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class QualityComparator
{
    public function __construct(
        private CoverageDiffer $differ = new CoverageDiffer(),
        private ComplexityDiffer $complexityDiffer = new ComplexityDiffer(),
        private TypeCoverageDiffer $typeCoverageDiffer = new TypeCoverageDiffer(),
    ) {
    }

    public function compare(
        QualitySnapshot $snapshot,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
    ): QualityDiff {
        return new QualityDiff(
            coverage: $this->compareCoverage($snapshot->coverage, $storage, $base, $strategy, $ref),
            complexity: $this->compareComplexity($snapshot->complexity, $storage, $base, $strategy, $ref),
            types: $this->compareTypes($snapshot->types, $storage, $base, $strategy, $ref),
            metadata: $snapshot->metadata,
        );
    }

    private function compareCoverage(
        ?CoverageSummary $current,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
    ): ?CoverageDiff {
        if ($current === null) {
            return null;
        }

        $baseline = $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Coverage);

        return $this->differ->diff(
            current: $current,
            baseline: $baseline?->snapshot->coverage,
            baselineCommit: $baseline?->commitSha,
            commitsBehindTarget: $baseline->commitsBehindTarget ?? 0,
        );
    }

    private function compareComplexity(
        ?ComplexitySummary $current,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
    ): ?ComplexityDiff {
        if ($current === null) {
            return null;
        }

        $baseline = $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Complexity);

        return $this->complexityDiffer->diff(
            current: $current,
            baseline: $baseline?->snapshot->complexity,
            baselineCommit: $baseline?->commitSha,
            commitsBehindTarget: $baseline->commitsBehindTarget ?? 0,
        );
    }

    private function compareTypes(
        ?TypeCoverageSummary $current,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
    ): ?TypeCoverageDiff {
        if ($current === null) {
            return null;
        }

        $baseline = $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Types);

        return $this->typeCoverageDiffer->diff(
            current: $current,
            baseline: $baseline?->snapshot->types,
            baselineCommit: $baseline?->commitSha,
            commitsBehindTarget: $baseline->commitsBehindTarget ?? 0,
        );
    }
}
