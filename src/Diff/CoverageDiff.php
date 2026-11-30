<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Coverage\CoverageSummary;

final readonly class CoverageDiff
{
    public ?float $projectPercentageDelta;
    public ?int $projectStatementsDelta;
    public ?int $projectCoveredDelta;
    public ?float $projectMaxCrapDelta;
    public ?int $projectCrapHotspotsDelta;

    /**
     * @param array<string, ItemDiff> $changedItems
     */
    public function __construct(
        public CoverageSummary $current,
        public ?CoverageSummary $baseline = null,
        public ?string $baselineCommit = null,
        public array $changedItems = [],
        public int $commitsBehindTarget = 0,
    ) {
        if ($baseline !== null) {
            $this->projectPercentageDelta = round($current->project->percentage - $baseline->project->percentage, 2);
            $this->projectStatementsDelta = $current->project->statements - $baseline->project->statements;
            $this->projectCoveredDelta = $current->project->covered - $baseline->project->covered;
            $this->projectMaxCrapDelta = ($baseline->project->maxCrap !== null && $current->project->maxCrap !== null)
                ? round($current->project->maxCrap - $baseline->project->maxCrap, 2)
                : null;
            $this->projectCrapHotspotsDelta = ($baseline->project->crapHotspots !== null && $current->project->crapHotspots !== null)
                ? $current->project->crapHotspots - $baseline->project->crapHotspots
                : null;
        } else {
            $this->projectPercentageDelta = null;
            $this->projectStatementsDelta = null;
            $this->projectCoveredDelta = null;
            $this->projectMaxCrapDelta = null;
            $this->projectCrapHotspotsDelta = null;
        }
    }
}
