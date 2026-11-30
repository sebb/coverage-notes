<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Types;

final readonly class TypeBucket
{
    public float $percentage;

    public function __construct(
        public int $typed,
        public int $total,
        ?float $percentage = null,
    ) {
        $this->percentage = $percentage ?? self::calculatePercentage($typed, $total);
    }

    public static function calculatePercentage(int $typed, int $total): float
    {
        if ($total <= 0) {
            return 100.0;
        }

        return round(($typed / $total) * 100, 2);
    }

    public function add(self $other): self
    {
        return new self(
            typed: $this->typed + $other->typed,
            total: $this->total + $other->total,
        );
    }

    public function equals(self $other): bool
    {
        return $this->typed === $other->typed
            && $this->total === $other->total
            && $this->percentage === $other->percentage;
    }
}
