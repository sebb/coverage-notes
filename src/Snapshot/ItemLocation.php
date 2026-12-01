<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

final readonly class ItemLocation
{
    public function __construct(
        public string $path,
        public int $line = 1,
    ) {
    }
}
