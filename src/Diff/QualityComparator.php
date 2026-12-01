<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;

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
        $coverageBaseline = $snapshot->coverage !== null
            ? $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Coverage)
            : null;
        $complexityBaseline = $snapshot->complexity !== null
            ? $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Complexity)
            : null;
        $typesBaseline = $snapshot->types !== null
            ? $storage->resolveBaseline($base, $strategy, $ref, requiredSection: MetricSection::Types)
            : null;

        return new QualityDiff(
            coverage: $snapshot->coverage !== null ? $this->differ->diff(
                current: $snapshot->coverage,
                baseline: $coverageBaseline?->snapshot->coverage,
                baselineCommit: $coverageBaseline?->commitSha,
                commitsBehindTarget: $coverageBaseline->commitsBehindTarget ?? 0,
            ) : null,
            complexity: $snapshot->complexity !== null ? $this->complexityDiffer->diff(
                current: $snapshot->complexity,
                baseline: $complexityBaseline?->snapshot->complexity,
                baselineCommit: $complexityBaseline?->commitSha,
                commitsBehindTarget: $complexityBaseline->commitsBehindTarget ?? 0,
            ) : null,
            types: $snapshot->types !== null ? $this->typeCoverageDiffer->diff(
                current: $snapshot->types,
                baseline: $typesBaseline?->snapshot->types,
                baselineCommit: $typesBaseline?->commitSha,
                commitsBehindTarget: $typesBaseline->commitsBehindTarget ?? 0,
            ) : null,
        );
    }
}
