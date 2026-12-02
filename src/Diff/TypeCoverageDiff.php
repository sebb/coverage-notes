<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class TypeCoverageDiff
{
    public ?float $projectPercentageDelta;
    public ?int $projectTypedDelta;
    public ?int $projectTotalDelta;
    public ?int $projectMixedDelta;

    /**
     * @param array<string, TypeCoverageItemDiff> $changedItems
     */
    public function __construct(
        public TypeCoverageSummary $current,
        public ?TypeCoverageSummary $baseline = null,
        public ?string $baselineCommit = null,
        public array $changedItems = [],
        public int $commitsBehindTarget = 0,
    ) {
        if ($baseline !== null) {
            $this->projectPercentageDelta = round($current->project->percentage - $baseline->project->percentage, 2);
            $this->projectTypedDelta = $current->project->typed - $baseline->project->typed;
            $this->projectTotalDelta = $current->project->total - $baseline->project->total;
            $this->projectMixedDelta = ($baseline->project->mixed !== null && $current->project->mixed !== null)
                ? $current->project->mixed - $baseline->project->mixed
                : null;
        } else {
            $this->projectPercentageDelta = null;
            $this->projectTypedDelta = null;
            $this->projectTotalDelta = null;
            $this->projectMixedDelta = null;
        }
    }
}
