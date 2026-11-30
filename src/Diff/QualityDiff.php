<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

final readonly class QualityDiff
{
    public function __construct(
        public ?CoverageDiff $coverage = null,
        public ?ComplexityDiff $complexity = null,
        public ?TypeCoverageDiff $types = null,
    ) {
    }
}
