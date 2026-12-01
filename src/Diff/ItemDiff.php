<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Coverage\ItemMetrics;

final readonly class ItemDiff
{
    public float $percentageDelta;
    public int $statementsDelta;
    public int $coveredDelta;
    public ?float $maxCrapDelta;
    public ?int $crapHotspotsDelta;

    public function __construct(
        public string $name,
        public ItemChangeType $type,
        public ?ItemMetrics $baseline,
        public ?ItemMetrics $current,
    ) {
        $basePct = $baseline->percentage ?? 0.0;
        $currPct = $current->percentage ?? 0.0;

        $this->percentageDelta = match ($type) {
            ItemChangeType::Added => $currPct,
            ItemChangeType::Removed => -$basePct,
            ItemChangeType::Modified => round($currPct - $basePct, 2),
        };

        $this->statementsDelta = ($current->statements ?? 0) - ($baseline->statements ?? 0);
        $this->coveredDelta = ($current->covered ?? 0) - ($baseline->covered ?? 0);

        $this->maxCrapDelta = ($baseline?->maxCrap !== null && $current?->maxCrap !== null)
            ? round($current->maxCrap - $baseline->maxCrap, 2)
            : null;
        $this->crapHotspotsDelta = ($baseline?->crapHotspots !== null && $current?->crapHotspots !== null)
            ? $current->crapHotspots - $baseline->crapHotspots
            : null;
    }

    public function isNewWithLowCoverage(float $threshold = 0.0): bool
    {
        if ($this->type !== ItemChangeType::Added || $this->current === null || $this->current->statements <= 0) {
            return false;
        }

        return $threshold > 0.0
            ? $this->current->percentage < $threshold
            : $this->current->percentage <= 0.0;
    }
}
