<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class TypeCoverageDiffer
{
    public function diff(
        TypeCoverageSummary $current,
        ?TypeCoverageSummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): TypeCoverageDiff {
        if ($baseline === null) {
            return new TypeCoverageDiff(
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
                $changedItems[$key] = new TypeCoverageItemDiff(
                    name: $key,
                    type: ItemChangeType::Added,
                    baseline: null,
                    current: $currItem,
                );
                continue;
            }

            if ($baseItem !== null && $currItem === null) {
                $changedItems[$key] = new TypeCoverageItemDiff(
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
                    $baseItem->percentage !== $currItem->percentage
                    || $baseItem->typed !== $currItem->typed
                    || $baseItem->total !== $currItem->total
                )
            ) {
                $changedItems[$key] = new TypeCoverageItemDiff(
                    name: $key,
                    type: ItemChangeType::Modified,
                    baseline: $baseItem,
                    current: $currItem,
                );
            }
        }

        return new TypeCoverageDiff(
            current: $current,
            baseline: $baseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
