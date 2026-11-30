<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use Sebb\QualityNotes\Snapshot\QualitySnapshot;

final readonly class ResolvedBaseline
{
    public function __construct(
        public string $commitSha,
        public QualitySnapshot $snapshot,
        public int $commitsBehindTarget = 0,
    ) {
    }
}
