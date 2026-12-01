<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use InvalidArgumentException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;

final readonly class SnapshotAssembler
{
    public function __construct(
        private CloverParser $parser = new CloverParser(),
        private SourceAnalyzer $sourceAnalyzer = new SourceAnalyzer(),
    ) {
    }

    /**
     * @param list<string> $source
     */
    public function collect(?string $clover, array $source, ?string $workspace = null): QualitySnapshot
    {
        if ($clover === null && $source === []) {
            throw new InvalidArgumentException('No metric inputs provided. Specify at least one collector option (e.g. --clover=coverage.xml or --source=src).');
        }

        $coverage = $clover !== null ? $this->parser->parseFile($clover, $workspace) : null;
        $analysis = $source !== [] ? $this->sourceAnalyzer->analyze($source, $workspace) : null;
        $metadata = ($analysis->metadata ?? new SourceMetadata())
            ->merge($coverage->metadata ?? new SourceMetadata());

        return new QualitySnapshot(
            coverage: $coverage,
            complexity: $analysis?->complexity,
            types: $analysis?->types,
            metadata: $metadata,
        );
    }
}
