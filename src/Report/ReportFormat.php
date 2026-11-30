<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

enum ReportFormat: string
{
    case Console = 'console';
    case Markdown = 'markdown';
    case Json = 'json';
}
