<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

final readonly class CodeQualityFindingCollection
{
    /**
     * @param list<CodeQualityFinding> $findings
     */
    public function __construct(
        public array $findings,
        public int $skippedNonRelativePaths = 0,
    ) {
    }
}
