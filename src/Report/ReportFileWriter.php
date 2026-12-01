<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use RuntimeException;

final readonly class ReportFileWriter
{
    public function write(string $path, string $content, string $label = 'report'): void
    {
        $directory = dirname($path);
        if ($directory !== '' && $directory !== '.' && !is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Failed to create directory "%s" for %s.', $directory, $label));
        }

        if (@file_put_contents($path, $content) === false) {
            throw new RuntimeException(sprintf('Failed to write %s to "%s".', $label, $path));
        }
    }
}
