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
}
