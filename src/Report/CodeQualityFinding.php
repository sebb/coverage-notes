<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use JsonSerializable;

final readonly class CodeQualityFinding implements JsonSerializable
{
    public int $line;

    public function __construct(
        public string $description,
        public string $checkName,
        public string $fingerprint,
        public CodeQualitySeverity $severity,
        public string $path,
        int $line,
        public string $title = '',
        public CodeQualityFindingScope $scope = CodeQualityFindingScope::Hotspot,
        public ?string $itemKey = null,
    ) {
        $this->line = max(1, $line);
    }

    /**
     * @return array{
     *     description: string,
     *     check_name: string,
     *     fingerprint: string,
     *     severity: string,
     *     location: array{path: string, lines: array{begin: int}}
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'description' => $this->description,
            'check_name' => $this->checkName,
            'fingerprint' => $this->fingerprint,
            'severity' => $this->severity->value,
            'location' => [
                'path' => $this->path,
                'lines' => [
                    'begin' => $this->line,
                ],
            ],
        ];
    }
}
