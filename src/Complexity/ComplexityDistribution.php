<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Complexity;

final readonly class ComplexityDistribution
{
    public function __construct(
        public int $total,
        public float $avg,
        public int $max,
        public ?int $hotspots = null,
    ) {
    }
}
