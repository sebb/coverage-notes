<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Types\TypeBucket;

final readonly class TypeCoverageItemDiff
{
    public float $percentageDelta;
    public int $typedDelta;
    public int $totalDelta;
    public ?int $mixedDelta;

    public function __construct(
        public string $name,
        public ItemChangeType $type,
        public ?TypeBucket $baseline,
        public ?TypeBucket $current,
    ) {
        $basePct = $baseline->percentage ?? 0.0;
        $currPct = $current->percentage ?? 0.0;

        $this->percentageDelta = match ($type) {
            ItemChangeType::Added => $currPct,
            ItemChangeType::Removed => -$basePct,
            ItemChangeType::Modified => round($currPct - $basePct, 2),
        };

        $this->typedDelta = ($current->typed ?? 0) - ($baseline->typed ?? 0);
        $this->totalDelta = ($current->total ?? 0) - ($baseline->total ?? 0);
        $this->mixedDelta = ($baseline?->mixed !== null && $current?->mixed !== null)
            ? $current->mixed - $baseline->mixed
            : null;
    }
}
