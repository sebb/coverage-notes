<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Types;

final readonly class TypeCoverageMetrics
{
    public float $percentage;

    public function __construct(
        public int $typed,
        public int $total,
        public TypeBucket $params,
        public TypeBucket $returns,
        public TypeBucket $properties,
        public TypeBucket $constants,
        ?float $percentage = null,
        public ?int $mixed = null,
    ) {
        $this->percentage = $percentage ?? TypeBucket::calculatePercentage($typed, $total);
    }

    public static function empty(): self
    {
        $zero = new TypeBucket(0, 0, mixed: 0);

        return new self(
            typed: 0,
            total: 0,
            params: $zero,
            returns: $zero,
            properties: $zero,
            constants: $zero,
            mixed: 0,
        );
    }

    public static function fromBuckets(
        TypeBucket $params,
        TypeBucket $returns,
        TypeBucket $properties,
        TypeBucket $constants,
    ): self {
        $hasMixed = $params->mixed !== null
            || $returns->mixed !== null
            || $properties->mixed !== null
            || $constants->mixed !== null;

        $mixed = $hasMixed
            ? ($params->mixed ?? 0) + ($returns->mixed ?? 0) + ($properties->mixed ?? 0) + ($constants->mixed ?? 0)
            : null;

        return new self(
            typed: $params->typed + $returns->typed + $properties->typed + $constants->typed,
            total: $params->total + $returns->total + $properties->total + $constants->total,
            params: $params,
            returns: $returns,
            properties: $properties,
            constants: $constants,
            mixed: $mixed,
        );
    }

    public function add(self $other): self
    {
        return self::fromBuckets(
            params: $this->params->add($other->params),
            returns: $this->returns->add($other->returns),
            properties: $this->properties->add($other->properties),
            constants: $this->constants->add($other->constants),
        );
    }
}
