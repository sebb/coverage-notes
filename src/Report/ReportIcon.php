<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

enum ReportIcon: string
{
    case Summary = '📊';
    case TestCoverage = '🛡️';
    case Crap = '💩';
    case CognitiveComplexity = '🧠';
    case CyclomaticComplexity = '🕸️';
    case TypeCoverage = '🧩';
    case Improved = '🟢';
    case Regressed = '🔴';
    case Unchanged = '⚪';
    case Added = '🆕';
    case Removed = '🗑️';
    case Warning = '⚠️';
}
