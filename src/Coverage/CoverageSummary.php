<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Coverage;

use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class CoverageSummary
{
    /**
     * @param array<string, ItemMetrics> $items Sorted map of class FQCN or relative file path to metrics
     */
    public function __construct(
        public ItemMetrics $project,
        public array $items = [],
        #[Ignore]
        public SourceMetadata $metadata = new SourceMetadata(),
    ) {
    }
}
