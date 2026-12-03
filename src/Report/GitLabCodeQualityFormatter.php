<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class GitLabCodeQualityFormatter
{
    public function __construct(
        private CodeQualityFindingCollector $collector = new CodeQualityFindingCollector(),
    ) {
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): CodeQualityReport
    {
        $collection = $this->collector->collect($diff, $newFileCoverageThreshold);

        return new CodeQualityReport(
            json: json_encode($collection->findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            skippedNonRelativePaths: $collection->skippedNonRelativePaths,
        );
    }
}
