<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Types\TypeBucket;

final readonly class UnifiedItemRow
{
    public function __construct(
        public string $name,
        public ?ItemDiff $coverageDiff = null,
        public ?ItemMetrics $currentCoverage = null,
        public ?ComplexityItemDiff $complexityDiff = null,
        public ?ComplexityItemMetrics $currentComplexity = null,
        public ?TypeCoverageItemDiff $typesDiff = null,
        public ?TypeBucket $currentTypes = null,
    ) {
    }

    public function hasCrap(): bool
    {
        return $this->currentCoverage?->maxCrap !== null
            || $this->coverageDiff?->baseline?->maxCrap !== null;
    }

    public function isRemoved(): bool
    {
        return $this->coverageDiff?->type === ItemChangeType::Removed
            || $this->complexityDiff?->type === ItemChangeType::Removed
            || $this->typesDiff?->type === ItemChangeType::Removed;
    }

    public function isRemovedEverywhere(): bool
    {
        if ($this->currentCoverage !== null || $this->currentComplexity !== null || $this->currentTypes !== null) {
            return false;
        }

        return $this->isRemoved();
    }

    public function isComplexityWorse(): bool
    {
        if ($this->complexityDiff?->type !== ItemChangeType::Modified) {
            return false;
        }

        return $this->complexityDiff->cognitiveMaxDelta > 0
            || $this->complexityDiff->cyclomaticMaxDelta > 0
            || $this->complexityDiff->cognitiveTotalDelta > 0
            || $this->complexityDiff->cyclomaticTotalDelta > 0;
    }

    public function isComplexityBetter(): bool
    {
        if ($this->complexityDiff?->type !== ItemChangeType::Modified || $this->isComplexityWorse()) {
            return false;
        }

        return $this->complexityDiff->cognitiveMaxDelta < 0
            || $this->complexityDiff->cyclomaticMaxDelta < 0
            || $this->complexityDiff->cognitiveTotalDelta < 0
            || $this->complexityDiff->cyclomaticTotalDelta < 0;
    }

    public function regressionCount(): int
    {
        $count = 0;
        if ($this->modifiedCoverageDelta() < 0.0) {
            ++$count;
        }
        if ($this->modifiedCrapDelta() > 0.0) {
            ++$count;
        }
        if ($this->isComplexityWorse()) {
            ++$count;
        }
        if ($this->modifiedTypesDelta() < 0.0 || $this->modifiedMixedDelta() > 0) {
            ++$count;
        }

        return $count;
    }

    public function hasImprovement(): bool
    {
        return $this->modifiedCoverageDelta() > 0.0
            || $this->modifiedCrapDelta() < 0.0
            || $this->isComplexityBetter()
            || $this->modifiedTypesDelta() > 0.0
            || $this->modifiedMixedDelta() < 0;
    }

    public function isAdded(): bool
    {
        return $this->coverageDiff?->type === ItemChangeType::Added
            || $this->complexityDiff?->type === ItemChangeType::Added
            || $this->typesDiff?->type === ItemChangeType::Added;
    }

    public function isAddedEverywhere(): bool
    {
        if (!$this->isAdded()) {
            return false;
        }

        return $this->sectionIsAbsentOrAdded($this->coverageDiff?->type, $this->currentCoverage !== null)
            && $this->sectionIsAbsentOrAdded($this->complexityDiff?->type, $this->currentComplexity !== null)
            && $this->sectionIsAbsentOrAdded($this->typesDiff?->type, $this->currentTypes !== null);
    }

    private function sectionIsAbsentOrAdded(?ItemChangeType $diffType, bool $hasCurrent): bool
    {
        if ($diffType === ItemChangeType::Added) {
            return true;
        }

        return $diffType === null && !$hasCurrent;
    }

    /**
     * @return array{int, int, float, float, int, float, string}
     */
    public function sortKey(float $newFileCoverageThreshold = 0.0): array
    {
        $regressions = $this->regressionCount();
        $covDelta = $this->modifiedCoverageDelta();
        $typeDelta = $this->modifiedTypesDelta();
        $crapDelta = $this->modifiedCrapDelta();

        if ($regressions > 0) {
            return [
                0,
                -$regressions,
                min(0.0, $covDelta),
                min(0.0, $typeDelta),
                -$this->worstComplexityIncrease(),
                -max(0.0, $crapDelta),
                $this->name,
            ];
        }

        if ($this->coverageDiff?->isNewWithLowCoverage($newFileCoverageThreshold) === true) {
            return [1, 0, $this->currentCoverage->percentage ?? 0.0, 0.0, 0, 0.0, $this->name];
        }

        if ($this->isAdded()) {
            return [2, 0, 0.0, 0.0, -($this->currentComplexity?->cognitive->max ?? 0), 0.0, $this->name];
        }

        if ($this->hasImprovement()) {
            return [
                3,
                0,
                -max(0.0, $covDelta),
                -max(0.0, $typeDelta),
                $this->bestComplexityReduction(),
                min(0.0, $crapDelta),
                $this->name,
            ];
        }

        if ($this->isRemovedEverywhere()) {
            return [6, 0, 0.0, 0.0, 0, 0.0, $this->name];
        }

        if ($this->isRemoved()) {
            return [5, 0, 0.0, 0.0, 0, 0.0, $this->name];
        }

        return [4, 0, 0.0, 0.0, 0, 0.0, $this->name];
    }

    private function modifiedCoverageDelta(): float
    {
        return $this->coverageDiff?->type === ItemChangeType::Modified
            ? $this->coverageDiff->percentageDelta
            : 0.0;
    }

    private function modifiedCrapDelta(): float
    {
        return $this->coverageDiff?->type === ItemChangeType::Modified
            ? ($this->coverageDiff->maxCrapDelta ?? 0.0)
            : 0.0;
    }

    private function modifiedTypesDelta(): float
    {
        return $this->typesDiff?->type === ItemChangeType::Modified
            ? $this->typesDiff->percentageDelta
            : 0.0;
    }

    private function modifiedMixedDelta(): int
    {
        return $this->typesDiff?->type === ItemChangeType::Modified
            ? ($this->typesDiff->mixedDelta ?? 0)
            : 0;
    }

    private function worstComplexityIncrease(): int
    {
        if ($this->complexityDiff?->type !== ItemChangeType::Modified) {
            return 0;
        }

        return max(
            $this->complexityDiff->cognitiveMaxDelta,
            $this->complexityDiff->cyclomaticMaxDelta,
            $this->complexityDiff->cognitiveTotalDelta,
            $this->complexityDiff->cyclomaticTotalDelta,
            0,
        );
    }

    private function bestComplexityReduction(): int
    {
        if (!$this->isComplexityBetter() || $this->complexityDiff === null) {
            return 0;
        }

        return min(
            $this->complexityDiff->cognitiveMaxDelta,
            $this->complexityDiff->cyclomaticMaxDelta,
            $this->complexityDiff->cognitiveTotalDelta,
            $this->complexityDiff->cyclomaticTotalDelta,
            0,
        );
    }
}
