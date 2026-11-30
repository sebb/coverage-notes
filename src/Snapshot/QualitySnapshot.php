<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use Sebb\QualityNotes\Coverage\CoverageSummary;

final readonly class QualitySnapshot
{
    public const int CURRENT_VERSION = 1;

    public function __construct(
        public int $version = self::CURRENT_VERSION,
        public ?CoverageSummary $coverage = null,
    ) {
    }

    public function hasSection(MetricSection $section): bool
    {
        return match ($section) {
            MetricSection::Coverage => $this->coverage !== null,
        };
    }

    public function isEmpty(): bool
    {
        return $this->coverage === null;
    }

    public function merge(self $incoming): self
    {
        return new self(
            version: self::CURRENT_VERSION,
            coverage: $incoming->coverage ?? $this->coverage,
        );
    }
}
