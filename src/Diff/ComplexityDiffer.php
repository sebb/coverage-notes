<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Complexity\ComplexitySummary;

final readonly class ComplexityDiffer
{
    public function diff(
        ComplexitySummary $current,
        ?ComplexitySummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): ComplexityDiff {
        if ($baseline === null) {
            return new ComplexityDiff(
                current: $current,
                baseline: null,
                baselineCommit: null,
                changedItems: [],
                commitsBehindTarget: 0,
            );
        }

        $allKeys = array_unique(array_merge(
            array_keys($baseline->items),
            array_keys($current->items),
        ));
        sort($allKeys);

        $changedItems = [];

        foreach ($allKeys as $key) {
            $baseItem = $baseline->items[$key] ?? null;
            $currItem = $current->items[$key] ?? null;

            if ($baseItem === null && $currItem !== null) {
                $changedItems[$key] = new ComplexityItemDiff(
                    name: $key,
                    type: ItemChangeType::Added,
                    baseline: null,
                    current: $currItem,
                );
                continue;
            }

            if ($baseItem !== null && $currItem === null) {
                $changedItems[$key] = new ComplexityItemDiff(
                    name: $key,
                    type: ItemChangeType::Removed,
                    baseline: $baseItem,
                    current: null,
                );
                continue;
            }

            if (
                $baseItem !== null
                && (
                    $baseItem->methods !== $currItem->methods
                    || $baseItem->ncloc !== $currItem->ncloc
                    || $baseItem->cognitive->total !== $currItem->cognitive->total
                    || $baseItem->cognitive->max !== $currItem->cognitive->max
                    || $baseItem->cognitive->hotspots !== $currItem->cognitive->hotspots
                    || $baseItem->cyclomatic->total !== $currItem->cyclomatic->total
                    || $baseItem->cyclomatic->max !== $currItem->cyclomatic->max
                )
            ) {
                $changedItems[$key] = new ComplexityItemDiff(
                    name: $key,
                    type: ItemChangeType::Modified,
                    baseline: $baseItem,
                    current: $currItem,
                );
            }
        }

        return new ComplexityDiff(
            current: $current,
            baseline: $baseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
