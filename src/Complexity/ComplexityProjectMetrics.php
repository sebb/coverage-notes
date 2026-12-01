<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Complexity;

final readonly class ComplexityProjectMetrics
{
    public function __construct(
        public int $files,
        public int $classes,
        public int $methods,
        public int $ncloc,
        public ComplexityDistribution $cyclomatic,
        public ComplexityDistribution $cognitive,
    ) {
    }
}
