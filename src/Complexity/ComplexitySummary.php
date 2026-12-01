<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Complexity;

final readonly class ComplexitySummary
{
    public const int COGNITIVE_HOTSPOT_THRESHOLD = 15;

    /**
     * @param array<string, ComplexityItemMetrics> $items Sorted map of class FQCN or relative file path to complexity metrics
     */
    public function __construct(
        public ComplexityProjectMetrics $project,
        public array $items = [],
    ) {
    }
}
