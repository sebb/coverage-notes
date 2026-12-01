<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

final readonly class CodeQualityReport
{
    public function __construct(
        public string $json,
        public int $skippedNonRelativePaths = 0,
    ) {
    }
}
