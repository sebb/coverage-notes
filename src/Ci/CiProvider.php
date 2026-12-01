<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

enum CiProvider: string
{
    case Auto = 'auto';
    case GitLab = 'gitlab';
    case GitHub = 'github';
    case Generic = 'generic';
}
