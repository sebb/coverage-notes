<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Config;

use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class ProjectConfig
{
    public const string DEFAULT_FILENAME = 'quality-notes.json';

    /**
     * @param ?list<string> $source
     */
    public function __construct(
        public ?string $clover = null,
        public ?string $cloverRoot = null,
        public ?array $source = null,
        public ?string $ref = null,
        public ?string $remote = null,
        public ?string $baseBranch = null,
        public ?BaselineResolutionStrategy $strategy = null,
        public ?string $gitlabCodequality = null,
        public ?string $markdownOut = null,
        public QualityGates $gates = new QualityGates(),
        public ?string $baseDirectory = null,
    ) {
    }

    public function resolveClover(?string $cliClover): ?string
    {
        return $cliClover ?? $this->resolveRelativeToBase($this->clover);
    }

    public function resolveCloverRoot(?string $cliCloverRoot): ?string
    {
        return $cliCloverRoot ?? $this->cloverRoot;
    }

    public function resolveBackfillClover(?string $cliClover): string
    {
        return $cliClover ?? $this->clover ?? 'coverage.xml';
    }

    /**
     * @param list<string> $cliSource
     *
     * @return list<string>
     */
    public function resolveSource(array $cliSource): array
    {
        if ($cliSource !== []) {
            return $cliSource;
        }

        if ($this->source === null) {
            return [];
        }

        return array_map(
            fn (string $entry): string => $this->resolveRelativeToBase($entry) ?? $entry,
            $this->source,
        );
    }

    public function resolveRef(?string $cliRef): string
    {
        return $cliRef ?? $this->ref ?? GitNotesStorage::DEFAULT_NOTES_REF;
    }

    public function resolveRemote(?string $cliRemote): string
    {
        return $cliRemote ?? $this->remote ?? 'origin';
    }

    public function resolveBaseBranch(?string $cliBaseBranch): ?string
    {
        return $cliBaseBranch ?? $this->baseBranch;
    }

    public function resolveCompareBase(?string $cliBase, string $effectiveRemote): string
    {
        return $cliBase ?? sprintf('%s/%s', $effectiveRemote, $this->baseBranch ?? 'main');
    }

    public function resolveStrategy(?BaselineResolutionStrategy $cliStrategy): BaselineResolutionStrategy
    {
        return $cliStrategy ?? $this->strategy ?? BaselineResolutionStrategy::MergeBase;
    }

    public function resolveGitlabCodequality(?string $cliPath): ?string
    {
        return $cliPath ?? $this->resolveRelativeToBase($this->gitlabCodequality);
    }

    public function resolveMarkdownOut(?string $cliPath): ?string
    {
        return $cliPath ?? $this->resolveRelativeToBase($this->markdownOut);
    }

    public function resolveGates(
        ?float $failUnder,
        ?float $maxDrop,
        ?float $maxCrap,
        ?int $maxCognitiveComplexity,
        ?int $maxComplexityIncrease,
        ?float $minTypeCoverage,
        ?float $maxTypeCoverageDrop,
        ?float $newFileCoverageThreshold,
        ?int $maxMixedTypes = null,
        ?int $maxMixedTypesIncrease = null,
    ): QualityGates {
        return new QualityGates(
            failUnder: $failUnder ?? $this->gates->failUnder,
            maxDrop: $maxDrop ?? $this->gates->maxDrop,
            maxCrap: $maxCrap ?? $this->gates->maxCrap,
            maxCognitiveComplexity: $maxCognitiveComplexity ?? $this->gates->maxCognitiveComplexity,
            maxComplexityIncrease: $maxComplexityIncrease ?? $this->gates->maxComplexityIncrease,
            minTypeCoverage: $minTypeCoverage ?? $this->gates->minTypeCoverage,
            maxTypeCoverageDrop: $maxTypeCoverageDrop ?? $this->gates->maxTypeCoverageDrop,
            newFileCoverageThreshold: $newFileCoverageThreshold ?? $this->gates->newFileCoverageThreshold,
            maxMixedTypes: $maxMixedTypes ?? $this->gates->maxMixedTypes,
            maxMixedTypesIncrease: $maxMixedTypesIncrease ?? $this->gates->maxMixedTypesIncrease,
        );
    }

    private function resolveRelativeToBase(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        if ($this->baseDirectory === null || PathHelper::isAbsolute($path)) {
            return $path;
        }

        return rtrim($this->baseDirectory, '/\\') . '/' . $path;
    }
}
