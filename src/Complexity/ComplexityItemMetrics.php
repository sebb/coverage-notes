<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Complexity;

final readonly class ComplexityItemMetrics
{
    public function __construct(
        public int $methods,
        public int $ncloc,
        public ComplexityDistribution $cyclomatic,
        public ComplexityDistribution $cognitive,
    ) {
    }
}
