<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Coverage;

final readonly class ItemMetrics
{
    public const float CRAP_HOTSPOT_THRESHOLD = 30.0;

    public float $percentage;

    public function __construct(
        public int $statements,
        public int $covered,
        ?float $percentage = null,
        public ?float $maxCrap = null,
        public ?int $crapHotspots = null,
    ) {
        $this->percentage = $percentage ?? self::calculatePercentage($covered, $statements);
    }

    public static function calculatePercentage(int $covered, int $statements): float
    {
        if ($statements <= 0) {
            return 100.0;
        }

        return round(($covered / $statements) * 100, 2);
    }

    public function equals(self $other): bool
    {
        return $this->statements === $other->statements
            && $this->covered === $other->covered
            && $this->percentage === $other->percentage
            && $this->maxCrap === $other->maxCrap
            && $this->crapHotspots === $other->crapHotspots;
    }
}
