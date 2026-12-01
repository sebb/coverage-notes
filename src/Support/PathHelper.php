<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Support;

final readonly class PathHelper
{
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:[\/\\\\]/', $path) === 1;
    }
}
