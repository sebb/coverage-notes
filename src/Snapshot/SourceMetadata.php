<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

final readonly class SourceMetadata
{
    /**
     * @param array<string, ItemLocation> $itemLocations
     * @param list<MethodHotspot>         $cognitiveHotspots
     * @param list<MethodHotspot>         $crapHotspots
     */
    public function __construct(
        public array $itemLocations = [],
        public array $cognitiveHotspots = [],
        public array $crapHotspots = [],
    ) {
    }

    public function merge(self $other): self
    {
        return new self(
            itemLocations: $this->itemLocations + $other->itemLocations,
            cognitiveHotspots: [...$this->cognitiveHotspots, ...$other->cognitiveHotspots],
            crapHotspots: [...$this->crapHotspots, ...$other->crapHotspots],
        );
    }

    public function resolveLocation(string $itemKey): ?ItemLocation
    {
        if (isset($this->itemLocations[$itemKey])) {
            return $this->itemLocations[$itemKey];
        }

        if (str_ends_with($itemKey, '.php') && !str_contains($itemKey, '\\')) {
            return new ItemLocation($itemKey, 1);
        }

        return null;
    }
}
