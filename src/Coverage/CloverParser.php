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
        $xml = $this->loadXml($xmlContent);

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
            $metrics = $this->extractFileItem($fileNode);
            if ($metrics === null) {
                continue;
            }

            if ($metrics->maxCrap !== null) {
                $projectMaxCrap = $this->maxNullableFloat($projectMaxCrap, $metrics->maxCrap);
                $projectCrapHotspots = ($projectCrapHotspots ?? 0) + ($metrics->crapHotspots ?? 0);
            }

            $key = $this->resolveItemKey($fileNode, $normalizedRoot);
            $items[$key] = isset($items[$key])
                ? $this->mergeItemMetrics($items[$key], $metrics)
                : $metrics;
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

    private function loadXml(string $xmlContent): SimpleXMLElement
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

        return $xml;
    }

    private function extractFileItem(SimpleXMLElement $fileNode): ?ItemMetrics
    {
        if (!isset($fileNode->metrics)) {
            return null;
        }

        $statements = (int) $fileNode->metrics['statements'];
        if ($statements === 0) {
            return null;
        }

        [$maxCrap, $hotspots] = $this->extractCrapMetrics($fileNode);

        return new ItemMetrics(
            statements: $statements,
            covered: (int) $fileNode->metrics['coveredstatements'],
            maxCrap: $maxCrap,
            crapHotspots: $hotspots,
        );
    }

    private function mergeItemMetrics(ItemMetrics $existing, ItemMetrics $incoming): ItemMetrics
    {
        $mergedHotspots = ($existing->crapHotspots !== null || $incoming->crapHotspots !== null)
            ? ($existing->crapHotspots ?? 0) + ($incoming->crapHotspots ?? 0)
            : null;

        return new ItemMetrics(
            statements: $existing->statements + $incoming->statements,
            covered: $existing->covered + $incoming->covered,
            maxCrap: $this->maxNullableFloat($existing->maxCrap, $incoming->maxCrap),
            crapHotspots: $mergedHotspots,
        );
    }

    private function maxNullableFloat(?float $a, ?float $b): ?float
    {
        if ($a === null) {
            return $b;
        }

        return $b === null ? $a : max($a, $b);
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
