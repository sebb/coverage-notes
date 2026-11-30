<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Types;

final readonly class TypeCoverageProjectMetrics
{
    public float $percentage;

    public function __construct(
        public int $typed,
        public int $total,
        public TypeBucket $params,
        public TypeBucket $returns,
        public TypeBucket $properties,
        public TypeBucket $constants,
        ?float $percentage = null,
    ) {
        $this->percentage = $percentage ?? TypeBucket::calculatePercentage($typed, $total);
    }
}
