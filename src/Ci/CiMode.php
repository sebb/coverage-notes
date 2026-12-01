<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

enum CiMode: string
{
    case Auto = 'auto';
    case Compare = 'compare';
    case Record = 'record';
}
