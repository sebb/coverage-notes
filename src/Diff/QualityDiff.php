<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class QualityDiff
{
    public function __construct(
        public ?CoverageDiff $coverage = null,
        public ?ComplexityDiff $complexity = null,
        public ?TypeCoverageDiff $types = null,
        #[Ignore]
        public SourceMetadata $metadata = new SourceMetadata(),
    ) {
    }
}
