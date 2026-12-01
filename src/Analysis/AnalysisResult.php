<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class AnalysisResult
{
    public function __construct(
        public ComplexitySummary $complexity,
        public TypeCoverageSummary $types,
        public SourceMetadata $metadata = new SourceMetadata(),
    ) {
    }
}
