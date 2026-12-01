<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

final readonly class CommentBodyFormatter
{
    public function format(
        string $marker,
        string $markdownReport,
        int $maxReportBytes,
        string $truncationNotice,
    ): string {
        if (strlen($markdownReport) <= $maxReportBytes) {
            return $marker . "\n" . $markdownReport;
        }

        $truncated = substr($markdownReport, 0, $maxReportBytes);
        $lastNewline = strrpos($truncated, "\n");
        if ($lastNewline !== false) {
            $truncated = substr($truncated, 0, $lastNewline);
        }

        return $marker . "\n" . $truncated . "\n" . $truncationNotice . "\n";
    }
}
