<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use Sebb\QualityNotes\Snapshot\QualitySnapshot;

final readonly class HistoryEntry
{
    public function __construct(
        public string $commitSha,
        public string $shortSha,
        public string $subject,
        public string $committedAt,
        public ?QualitySnapshot $snapshot,
        public ?string $firstParentSha = null,
    ) {
    }
}
