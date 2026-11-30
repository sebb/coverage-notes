<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Types;

final readonly class TypeCoverageSummary
{
    /**
     * @param array<string, TypeBucket> $items Sorted map of class FQCN or relative file path to type coverage metrics
     */
    public function __construct(
        public TypeCoverageProjectMetrics $project,
        public array $items = [],
    ) {
    }
}
