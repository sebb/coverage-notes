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

        $truncated = mb_strcut($markdownReport, 0, $maxReportBytes, 'UTF-8');
        $lastNewline = strrpos($truncated, "\n");
        if ($lastNewline !== false) {
            $truncated = substr($truncated, 0, $lastNewline);
        }

        $openDetails = preg_match_all('/<details\b[^>]*>/i', $truncated);
        $closeDetails = preg_match_all('/<\/details>/i', $truncated);
        if (is_int($openDetails) && is_int($closeDetails) && $openDetails > $closeDetails) {
            $truncated .= str_repeat("\n</details>", $openDetails - $closeDetails);
        }

        return $marker . "\n" . $truncated . "\n" . $truncationNotice . "\n";
    }
}
