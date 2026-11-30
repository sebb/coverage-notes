<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

enum BaselineResolutionStrategy: string
{
    case MergeBase = 'merge-base';
    case Direct = 'direct';
}
