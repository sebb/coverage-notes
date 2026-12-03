<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

enum CodeQualitySeverity: string
{
    case Info = 'info';
    case Minor = 'minor';
    case Major = 'major';
    case Critical = 'critical';
    case Blocker = 'blocker';

    public function rank(): int
    {
        return match ($this) {
            self::Info => 1,
            self::Minor => 2,
            self::Major => 3,
            self::Critical => 4,
            self::Blocker => 5,
        };
    }
}
