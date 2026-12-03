<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

enum CodeQualityFindingScope
{
    case DiffRegression;
    case Hotspot;
}
