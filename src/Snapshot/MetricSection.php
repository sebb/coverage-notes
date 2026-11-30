<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

enum MetricSection: string
{
    case Coverage = 'coverage';
    case Complexity = 'complexity';
    case Types = 'types';
}
