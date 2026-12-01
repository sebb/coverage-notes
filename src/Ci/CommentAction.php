<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

enum CommentAction: string
{
    case Created = 'created';
    case Updated = 'updated';
}
