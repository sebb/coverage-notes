<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;

final readonly class ComplexityItemDiff
{
    public int $cognitiveMaxDelta;
    public int $cognitiveTotalDelta;
    public int $cognitiveHotspotsDelta;
    public int $cyclomaticMaxDelta;
    public int $cyclomaticTotalDelta;
    public int $nclocDelta;
    public int $methodsDelta;

    public function __construct(
        public string $name,
        public ItemChangeType $type,
        public ?ComplexityItemMetrics $baseline,
        public ?ComplexityItemMetrics $current,
    ) {
        $this->cognitiveMaxDelta = ($current->cognitive->max ?? 0) - ($baseline->cognitive->max ?? 0);
        $this->cognitiveTotalDelta = ($current->cognitive->total ?? 0) - ($baseline->cognitive->total ?? 0);
        $this->cognitiveHotspotsDelta = ($current->cognitive->hotspots ?? 0) - ($baseline->cognitive->hotspots ?? 0);
        $this->cyclomaticMaxDelta = ($current->cyclomatic->max ?? 0) - ($baseline->cyclomatic->max ?? 0);
        $this->cyclomaticTotalDelta = ($current->cyclomatic->total ?? 0) - ($baseline->cyclomatic->total ?? 0);
        $this->nclocDelta = ($current->ncloc ?? 0) - ($baseline->ncloc ?? 0);
        $this->methodsDelta = ($current->methods ?? 0) - ($baseline->methods ?? 0);
    }
}
