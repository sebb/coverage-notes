<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

final readonly class MethodHotspot
{
    public function __construct(
        public string $itemKey,
        public string $methodName,
        public string $path,
        public int $line,
        public float $value,
    ) {
    }
}
