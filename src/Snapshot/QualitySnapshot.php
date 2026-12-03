<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class QualitySnapshot
{
    public const int CURRENT_VERSION = 1;

    /**
     * @param array<array-key, mixed> $extra Unknown top-level fields preserved for forward compatibility
     */
    public function __construct(
        public int $version = self::CURRENT_VERSION,
        public ?CoverageSummary $coverage = null,
        public ?ComplexitySummary $complexity = null,
        public ?TypeCoverageSummary $types = null,
        #[Ignore]
        public array $extra = [],
        #[Ignore]
        public SourceMetadata $metadata = new SourceMetadata(),
    ) {
    }

    public function hasSection(MetricSection $section): bool
    {
        return match ($section) {
            MetricSection::Coverage => $this->coverage !== null,
            MetricSection::Complexity => $this->complexity !== null,
            MetricSection::Types => $this->types !== null,
        };
    }

    #[Ignore]
    public function isEmpty(): bool
    {
        return $this->version <= self::CURRENT_VERSION
            && $this->coverage === null
            && $this->complexity === null
            && $this->types === null
            && $this->extra === [];
    }

    #[Ignore]
    public function formatSummary(): string
    {
        $details = [];

        if ($this->coverage !== null) {
            $project = $this->coverage->project;
            $details[] = sprintf('coverage %.2f%% (%d/%d statements)', $project->percentage, $project->covered, $project->statements);
        }

        if ($this->complexity !== null && $this->types !== null) {
            $mixedSuffix = ($this->types->project->mixed ?? 0) > 0
                ? sprintf(', %d mixed', $this->types->project->mixed)
                : '';

            $details[] = sprintf(
                'cognitive max %d / avg %.2f, types %.2f%% (%d/%d%s)',
                $this->complexity->project->cognitive->max,
                $this->complexity->project->cognitive->avg,
                $this->types->project->percentage,
                $this->types->project->typed,
                $this->types->project->total,
                $mixedSuffix,
            );
        }

        return implode('; ', $details);
    }

    public function merge(self $incoming): self
    {
        if (
            $this->version < 1
            || $this->version > self::CURRENT_VERSION
            || $incoming->version < 1
            || $incoming->version > self::CURRENT_VERSION
        ) {
            throw new RuntimeException(sprintf('Cannot merge quality note with unsupported schema version (existing: %d, incoming: %d, supported: 1..%d).', $this->version, $incoming->version, self::CURRENT_VERSION));
        }

        return new self(
            version: max($this->version, $incoming->version),
            coverage: $incoming->coverage ?? $this->coverage,
            complexity: $incoming->complexity ?? $this->complexity,
            types: $incoming->types ?? $this->types,
            extra: array_replace($this->extra, $incoming->extra),
        );
    }
}
