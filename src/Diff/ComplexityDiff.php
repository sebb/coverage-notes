<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Complexity\ComplexitySummary;

final readonly class ComplexityDiff
{
    public ?int $cognitiveMaxDelta;
    public ?float $cognitiveAvgDelta;
    public ?int $cognitiveHotspotsDelta;
    public ?int $cyclomaticMaxDelta;
    public ?float $cyclomaticAvgDelta;
    public ?int $nclocDelta;
    public ?int $methodsDelta;

    /**
     * @param array<string, ComplexityItemDiff> $changedItems
     */
    public function __construct(
        public ComplexitySummary $current,
        public ?ComplexitySummary $baseline = null,
        public ?string $baselineCommit = null,
        public array $changedItems = [],
        public int $commitsBehindTarget = 0,
    ) {
        if ($baseline !== null) {
            $this->cognitiveMaxDelta = $current->project->cognitive->max - $baseline->project->cognitive->max;
            $this->cognitiveAvgDelta = round($current->project->cognitive->avg - $baseline->project->cognitive->avg, 2);
            $this->cognitiveHotspotsDelta = ($current->project->cognitive->hotspots ?? 0) - ($baseline->project->cognitive->hotspots ?? 0);
            $this->cyclomaticMaxDelta = $current->project->cyclomatic->max - $baseline->project->cyclomatic->max;
            $this->cyclomaticAvgDelta = round($current->project->cyclomatic->avg - $baseline->project->cyclomatic->avg, 2);
            $this->nclocDelta = $current->project->ncloc - $baseline->project->ncloc;
            $this->methodsDelta = $current->project->methods - $baseline->project->methods;
        } else {
            $this->cognitiveMaxDelta = null;
            $this->cognitiveAvgDelta = null;
            $this->cognitiveHotspotsDelta = null;
            $this->cyclomaticMaxDelta = null;
            $this->cyclomaticAvgDelta = null;
            $this->nclocDelta = null;
            $this->methodsDelta = null;
        }
    }
}
