<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use InvalidArgumentException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;

final readonly class SnapshotAssembler
{
    public function __construct(
        private CloverParser $parser,
        private SourceAnalyzer $sourceAnalyzer,
    ) {
    }

    /**
     * @param list<string> $source
     */
    public function collect(?string $clover, array $source, ?string $workspace = null, ?string $cloverRoot = null): QualitySnapshot
    {
        if ($clover === null && $source === []) {
            throw new InvalidArgumentException('No metric inputs provided. Specify at least one collector option (e.g. --clover=coverage.xml or --source=src).');
        }

        if ($cloverRoot !== null && !$this->isAbsolutePath($cloverRoot)) {
            throw new InvalidArgumentException(sprintf('The --clover-root option "%s" must be an absolute path.', $cloverRoot));
        }

        $coverage = $clover !== null ? $this->parser->parseFile($clover, $cloverRoot ?? $workspace) : null;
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

    private function isAbsolutePath(string $path): bool
    {
        $trimmed = trim($path);

        return $trimmed !== '' && (str_starts_with($trimmed, '/') || preg_match('/^[a-zA-Z]:[\/\\\\]/', $trimmed) === 1);
    }
}
