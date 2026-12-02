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
        public ?int $mixed = null,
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
        $mixed = ($this->mixed !== null || $other->mixed !== null)
            ? ($this->mixed ?? 0) + ($other->mixed ?? 0)
            : null;

        return new self(
            typed: $this->typed + $other->typed,
            total: $this->total + $other->total,
            mixed: $mixed,
        );
    }

    public function equals(self $other): bool
    {
        return $this->typed === $other->typed
            && $this->total === $other->total
            && $this->percentage === $other->percentage
            && $this->mixed === $other->mixed;
    }

    public function hasComparableChangesFrom(self $baseline): bool
    {
        if (
            $this->typed !== $baseline->typed
            || $this->total !== $baseline->total
            || $this->percentage !== $baseline->percentage
        ) {
            return true;
        }

        return $this->mixed !== null
            && $baseline->mixed !== null
            && $this->mixed !== $baseline->mixed;
    }
}
