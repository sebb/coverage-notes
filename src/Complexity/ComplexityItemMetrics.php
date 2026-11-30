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

    public function equals(self $other): bool
    {
        return $this->methods === $other->methods
            && $this->ncloc === $other->ncloc
            && $this->cyclomatic->equals($other->cyclomatic)
            && $this->cognitive->equals($other->cognitive);
    }
}
