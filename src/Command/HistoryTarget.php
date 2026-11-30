<?php

declare(strict_types=1);

namespace Sebb\CoverageNotes\Command;

use InvalidArgumentException;

final readonly class HistoryTarget
{
    public const int DEFAULT_LIMIT = 10;

    public function __construct(
        public string $revisionRange,
        public ?int $limit,
    ) {
    }

    public static function resolve(?string $range, ?string $branch, ?int $limit): self
    {
        if ($range !== null && $branch !== null) {
            throw new InvalidArgumentException('Cannot specify both a commit range argument and the --branch option.');
        }

        $revisionRange = $range ?? $branch ?? 'HEAD';
        $effectiveLimit = $limit !== null
            ? max(1, $limit)
            : (self::isDotRange($revisionRange) ? null : self::DEFAULT_LIMIT);

        return new self($revisionRange, $effectiveLimit);
    }

    private static function isDotRange(string $revision): bool
    {
        return str_contains($revision, '..');
    }
}
