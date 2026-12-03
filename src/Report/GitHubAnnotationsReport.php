<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

final readonly class GitHubAnnotationsReport
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        public array $lines,
        public int $skippedNonRelativePaths = 0,
        public int $omittedErrors = 0,
        public int $omittedWarnings = 0,
    ) {
    }
}
