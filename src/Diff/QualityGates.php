<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use InvalidArgumentException;

final readonly class QualityGates
{
    public function __construct(
        public ?float $failUnder = null,
        public ?float $maxDrop = null,
        public ?float $maxCrap = null,
        public ?int $maxCognitiveComplexity = null,
        public ?int $maxComplexityIncrease = null,
        public ?float $minTypeCoverage = null,
        public ?float $maxTypeCoverageDrop = null,
        public ?float $newFileCoverageThreshold = null,
        public ?int $maxMixedTypes = null,
        public ?int $maxMixedTypesIncrease = null,
    ) {
    }

    public function validate(bool $hasClover, bool $hasSource): void
    {
        $this->validateOptionRanges();

        if (!$hasClover && !$hasSource) {
            return;
        }

        if (!$hasClover && $this->hasCoverageGate()) {
            throw new InvalidArgumentException('Coverage options (--fail-under, --max-drop, --max-crap, --new-file-coverage-threshold) require --clover.');
        }

        if (!$hasSource && $this->hasSourceGate()) {
            throw new InvalidArgumentException('Complexity and type coverage quality gates (--max-cognitive-complexity, --max-complexity-increase, --min-type-coverage, --max-type-coverage-drop, --max-mixed-types, --max-mixed-types-increase) require --source.');
        }
    }

    private function validateOptionRanges(): void
    {
        if ($this->newFileCoverageThreshold !== null && ($this->newFileCoverageThreshold < 0.0 || $this->newFileCoverageThreshold > 100.0)) {
            throw new InvalidArgumentException('The --new-file-coverage-threshold option must be between 0 and 100.');
        }

        if ($this->maxMixedTypes !== null && $this->maxMixedTypes < 0) {
            throw new InvalidArgumentException('The --max-mixed-types option must be greater than or equal to 0.');
        }

        if ($this->maxMixedTypesIncrease !== null && $this->maxMixedTypesIncrease < 0) {
            throw new InvalidArgumentException('The --max-mixed-types-increase option must be greater than or equal to 0.');
        }
    }

    private function hasCoverageGate(): bool
    {
        return $this->failUnder !== null
            || $this->maxDrop !== null
            || $this->maxCrap !== null
            || $this->newFileCoverageThreshold !== null;
    }

    private function hasSourceGate(): bool
    {
        return $this->maxCognitiveComplexity !== null
            || $this->maxComplexityIncrease !== null
            || $this->minTypeCoverage !== null
            || $this->maxTypeCoverageDrop !== null
            || $this->maxMixedTypes !== null
            || $this->maxMixedTypesIncrease !== null;
    }

    public function evaluate(QualityDiff $diff): ?string
    {
        if ($diff->coverage !== null) {
            $failure = $this->evaluateCoverageGates($diff->coverage);
            if ($failure !== null) {
                return $failure;
            }
        }

        if ($diff->complexity !== null) {
            $failure = $this->evaluateComplexityGates($diff->complexity);
            if ($failure !== null) {
                return $failure;
            }
        }

        if ($diff->types !== null) {
            return $this->evaluateTypeCoverageGates($diff->types);
        }

        return null;
    }

    public function effectiveNewFileCoverageThreshold(): float
    {
        return $this->newFileCoverageThreshold ?? 0.0;
    }

    public function isMissingMixedBaseline(QualityDiff $diff): bool
    {
        return $this->maxMixedTypesIncrease !== null
            && $diff->types?->baseline !== null
            && $diff->types->projectMixedDelta === null;
    }

    private function evaluateCoverageGates(CoverageDiff $diff): ?string
    {
        $project = $diff->current->project;

        if ($this->failUnder !== null && $project->percentage < $this->failUnder) {
            return sprintf('Coverage (%.2f%%) is below the required minimum threshold of %.2f%%.', $project->percentage, $this->failUnder);
        }

        if ($this->maxDrop !== null && $diff->projectPercentageDelta !== null) {
            $allowedDrop = abs($this->maxDrop);
            if ($diff->projectPercentageDelta < -$allowedDrop) {
                return sprintf(
                    'Coverage dropped by %.2f%% (from %.2f%% to %.2f%%), which exceeds the maximum allowed drop of %.2f%%.',
                    abs($diff->projectPercentageDelta),
                    $diff->baseline?->project->percentage ?? 0.0,
                    $project->percentage,
                    $allowedDrop,
                );
            }
        }

        if ($this->maxCrap !== null && $project->maxCrap !== null && $project->maxCrap > $this->maxCrap) {
            return sprintf('Max CRAP index (%.2f) exceeds the maximum allowed threshold of %.2f.', $project->maxCrap, $this->maxCrap);
        }

        return null;
    }

    private function evaluateComplexityGates(ComplexityDiff $diff): ?string
    {
        $currentMax = $diff->current->project->cognitive->max;

        if ($this->maxCognitiveComplexity !== null && $currentMax > $this->maxCognitiveComplexity) {
            return sprintf('Max cognitive complexity (%d) exceeds the maximum allowed threshold of %d.', $currentMax, $this->maxCognitiveComplexity);
        }

        if ($this->maxComplexityIncrease !== null && $diff->cognitiveMaxDelta !== null) {
            $allowedIncrease = abs($this->maxComplexityIncrease);
            if ($diff->cognitiveMaxDelta > $allowedIncrease) {
                return sprintf(
                    'Max cognitive complexity increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                    $diff->cognitiveMaxDelta,
                    $diff->baseline?->project->cognitive->max ?? 0,
                    $currentMax,
                    $allowedIncrease,
                );
            }
        }

        return null;
    }

    private function evaluateTypeCoverageGates(TypeCoverageDiff $diff): ?string
    {
        $project = $diff->current->project;

        if ($this->minTypeCoverage !== null && $project->percentage < $this->minTypeCoverage) {
            return sprintf('Type coverage (%.2f%%) is below the required minimum threshold of %.2f%%.', $project->percentage, $this->minTypeCoverage);
        }

        if ($this->maxTypeCoverageDrop !== null && $diff->projectPercentageDelta !== null) {
            $allowedTypeDrop = abs($this->maxTypeCoverageDrop);
            if ($diff->projectPercentageDelta < -$allowedTypeDrop) {
                return sprintf(
                    'Type coverage dropped by %.2f%% (from %.2f%% to %.2f%%), which exceeds the maximum allowed drop of %.2f%%.',
                    abs($diff->projectPercentageDelta),
                    $diff->baseline?->project->percentage ?? 0.0,
                    $project->percentage,
                    $allowedTypeDrop,
                );
            }
        }

        if ($this->maxMixedTypes !== null && $project->mixed !== null && $project->mixed > $this->maxMixedTypes) {
            return sprintf('Mixed type declarations (%d) exceed the maximum allowed threshold of %d.', $project->mixed, $this->maxMixedTypes);
        }

        if ($this->maxMixedTypesIncrease !== null && $diff->projectMixedDelta !== null && $diff->projectMixedDelta > $this->maxMixedTypesIncrease) {
            return sprintf(
                'Mixed type declarations increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                $diff->projectMixedDelta,
                $diff->baseline?->project->mixed ?? 0,
                $project->mixed ?? 0,
                $this->maxMixedTypesIncrease,
            );
        }

        return null;
    }
}
