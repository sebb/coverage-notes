<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Coverage;

use InvalidArgumentException;
use SimpleXMLElement;

final readonly class CloverParser
{
    public function parseFile(string $cloverFilePath, ?string $workspaceRoot = null): CoverageSummary
    {
        if (!is_file($cloverFilePath) || !is_readable($cloverFilePath)) {
            throw new InvalidArgumentException(sprintf('Clover XML file "%s" does not exist or is not readable.', $cloverFilePath));
        }

        $contents = file_get_contents($cloverFilePath);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('Failed to read Clover XML file "%s".', $cloverFilePath));
        }

        return $this->parseXml($contents, $workspaceRoot);
    }

    public function parseXml(string $xmlContent, ?string $workspaceRoot = null): CoverageSummary
    {
        $previousUseErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlContent);
            if (!$xml instanceof SimpleXMLElement) {
                throw new InvalidArgumentException('Invalid Clover XML content.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);
        }

        if (!isset($xml->project->metrics)) {
            throw new InvalidArgumentException('Clover XML is missing <project><metrics> element.');
        }

        $projectMetricsNode = $xml->project->metrics;
        $projectStatements = (int) $projectMetricsNode['statements'];
        $projectCovered = (int) $projectMetricsNode['coveredstatements'];

        $normalizedRoot = $workspaceRoot !== null && $workspaceRoot !== ''
            ? rtrim(str_replace('\\', '/', $workspaceRoot), '/') . '/'
            : null;

        $items = [];
        $projectMaxCrap = null;
        $projectCrapHotspots = null;
        $fileNodes = $xml->xpath('//file') ?: [];

        foreach ($fileNodes as $fileNode) {
            if (!isset($fileNode->metrics)) {
                continue;
            }

            $fm = $fileNode->metrics;
            $statements = (int) $fm['statements'];
            $covered = (int) $fm['coveredstatements'];

            if ($statements === 0) {
                continue;
            }

            [$itemMaxCrap, $itemCrapHotspots] = $this->extractCrapMetrics($fileNode);
            if ($itemMaxCrap !== null) {
                $projectMaxCrap = $projectMaxCrap === null ? $itemMaxCrap : max($projectMaxCrap, $itemMaxCrap);
                $projectCrapHotspots = ($projectCrapHotspots ?? 0) + ($itemCrapHotspots ?? 0);
            }

            $key = $this->resolveItemKey($fileNode, $normalizedRoot);

            if (isset($items[$key])) {
                $existing = $items[$key];
                $mergedMaxCrap = match (true) {
                    $existing->maxCrap === null => $itemMaxCrap,
                    $itemMaxCrap === null => $existing->maxCrap,
                    default => max($existing->maxCrap, $itemMaxCrap),
                };
                $mergedHotspots = ($existing->crapHotspots !== null || $itemCrapHotspots !== null)
                    ? ($existing->crapHotspots ?? 0) + ($itemCrapHotspots ?? 0)
                    : null;

                $items[$key] = new ItemMetrics(
                    statements: $existing->statements + $statements,
                    covered: $existing->covered + $covered,
                    maxCrap: $mergedMaxCrap,
                    crapHotspots: $mergedHotspots,
                );
            } else {
                $items[$key] = new ItemMetrics(
                    statements: $statements,
                    covered: $covered,
                    maxCrap: $itemMaxCrap,
                    crapHotspots: $itemCrapHotspots,
                );
            }
        }

        ksort($items);

        return new CoverageSummary(
            project: new ItemMetrics(
                statements: $projectStatements,
                covered: $projectCovered,
                maxCrap: $projectMaxCrap,
                crapHotspots: $projectCrapHotspots,
            ),
            items: $items,
        );
    }

    /**
     * @return array{?float, ?int}
     */
    private function extractCrapMetrics(SimpleXMLElement $fileNode): array
    {
        $maxCrap = null;
        $hotspots = 0;
        $hasCrap = false;

        foreach ($fileNode->line as $lineNode) {
            if ((string) $lineNode['type'] !== 'method') {
                continue;
            }

            $rawCrap = trim((string) $lineNode['crap']);
            if ($rawCrap === '' || !is_numeric($rawCrap)) {
                continue;
            }

            $hasCrap = true;
            $crap = round((float) $rawCrap, 2);
            $maxCrap = $maxCrap === null ? $crap : max($maxCrap, $crap);
            if ($crap > ItemMetrics::CRAP_HOTSPOT_THRESHOLD) {
                ++$hotspots;
            }
        }

        return $hasCrap ? [$maxCrap, $hotspots] : [null, null];
    }

    private function resolveItemKey(SimpleXMLElement $fileNode, ?string $normalizedRoot): string
    {
        if (count($fileNode->class) === 1) {
            $className = trim((string) $fileNode->class[0]['name']);
            if ($className !== '') {
                return ltrim($className, '\\');
            }
        }

        $filePath = str_replace('\\', '/', (string) $fileNode['name']);
        if ($normalizedRoot !== null) {
            $realRoot = realpath(rtrim($normalizedRoot, '/'));
            $realPrefix = $realRoot !== false ? rtrim(str_replace('\\', '/', $realRoot), '/') . '/' : null;

            if (str_starts_with($filePath, $normalizedRoot)) {
                return substr($filePath, strlen($normalizedRoot));
            }

            if ($realPrefix !== null && str_starts_with($filePath, $realPrefix)) {
                return substr($filePath, strlen($realPrefix));
            }
        }

        return $filePath;
    }
}
