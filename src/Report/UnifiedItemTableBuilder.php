<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class UnifiedItemTableBuilder
{
    /**
     * @return list<UnifiedItemRow>
     */
    public function build(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): array
    {
        $names = array_values(array_unique(array_merge(
            array_keys($diff->coverage->changedItems ?? []),
            array_keys($diff->complexity->changedItems ?? []),
            array_keys($diff->types->changedItems ?? []),
        )));

        if ($names === []) {
            return [];
        }

        $rows = [];
        foreach ($names as $name) {
            $rows[] = new UnifiedItemRow(
                name: $name,
                coverageDiff: $diff->coverage->changedItems[$name] ?? null,
                currentCoverage: $diff->coverage->current->items[$name] ?? null,
                complexityDiff: $diff->complexity->changedItems[$name] ?? null,
                currentComplexity: $diff->complexity->current->items[$name] ?? null,
                typesDiff: $diff->types->changedItems[$name] ?? null,
                currentTypes: $diff->types->current->items[$name] ?? null,
            );
        }

        usort(
            $rows,
            static fn (UnifiedItemRow $a, UnifiedItemRow $b): int => $a->sortKey($newFileCoverageThreshold)
                <=> $b->sortKey($newFileCoverageThreshold),
        );

        return $rows;
    }
}
