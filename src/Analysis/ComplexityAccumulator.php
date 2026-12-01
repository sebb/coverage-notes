<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;

final readonly class ComplexityAccumulator
{
    public function __construct(
        public int $methods = 0,
        public int $ncloc = 0,
        public int $cyclomaticTotal = 0,
        public int $cyclomaticMax = 0,
        public int $cognitiveTotal = 0,
        public int $cognitiveMax = 0,
        public int $cognitiveHotspots = 0,
    ) {
    }

    public function withCallable(int $cyclomatic, int $cognitive): self
    {
        return new self(
            methods: $this->methods + 1,
            ncloc: $this->ncloc,
            cyclomaticTotal: $this->cyclomaticTotal + $cyclomatic,
            cyclomaticMax: max($this->cyclomaticMax, $cyclomatic),
            cognitiveTotal: $this->cognitiveTotal + $cognitive,
            cognitiveMax: max($this->cognitiveMax, $cognitive),
            cognitiveHotspots: $this->cognitiveHotspots + ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD ? 1 : 0),
        );
    }

    public function add(self $other): self
    {
        return new self(
            methods: $this->methods + $other->methods,
            ncloc: $this->ncloc + $other->ncloc,
            cyclomaticTotal: $this->cyclomaticTotal + $other->cyclomaticTotal,
            cyclomaticMax: max($this->cyclomaticMax, $other->cyclomaticMax),
            cognitiveTotal: $this->cognitiveTotal + $other->cognitiveTotal,
            cognitiveMax: max($this->cognitiveMax, $other->cognitiveMax),
            cognitiveHotspots: $this->cognitiveHotspots + $other->cognitiveHotspots,
        );
    }

    public function toItemMetrics(): ComplexityItemMetrics
    {
        return new ComplexityItemMetrics(
            methods: $this->methods,
            ncloc: $this->ncloc,
            cyclomatic: $this->buildDistribution($this->cyclomaticTotal, $this->cyclomaticMax),
            cognitive: $this->buildDistribution($this->cognitiveTotal, $this->cognitiveMax, $this->cognitiveHotspots),
        );
    }

    public function toProjectMetrics(int $files, int $classes): ComplexityProjectMetrics
    {
        return new ComplexityProjectMetrics(
            files: $files,
            classes: $classes,
            methods: $this->methods,
            ncloc: $this->ncloc,
            cyclomatic: $this->buildDistribution($this->cyclomaticTotal, $this->cyclomaticMax),
            cognitive: $this->buildDistribution($this->cognitiveTotal, $this->cognitiveMax, $this->cognitiveHotspots),
        );
    }

    private function buildDistribution(int $total, int $max, ?int $hotspots = null): ComplexityDistribution
    {
        return new ComplexityDistribution(
            total: $total,
            avg: $this->methods > 0 ? round($total / $this->methods, 2) : 0.0,
            max: $max,
            hotspots: $hotspots,
        );
    }
}
