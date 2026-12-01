<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Coverage;

use InvalidArgumentException;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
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
        $itemLocations = [];
        $crapHotspots = [];
        $projectMaxCrap = null;
        $projectCrapHotspots = null;
        $fileNodes = $xml->xpath('//file') ?: [];

        foreach ($fileNodes as $fileNode) {
            $relativePath = $this->resolveRelativePath($fileNode, $normalizedRoot);
            $key = $this->resolveItemKey($fileNode, $relativePath);
            $extracted = $this->extractFileItem($fileNode, $key, $relativePath);
            if ($extracted === null) {
                continue;
            }

            [$metrics, $fileHotspots] = $extracted;

            if ($metrics->maxCrap !== null) {
                $projectMaxCrap = max($projectMaxCrap ?? $metrics->maxCrap, $metrics->maxCrap);
                $projectCrapHotspots = ($projectCrapHotspots ?? 0) + ($metrics->crapHotspots ?? 0);
            }

            $itemLocations[$key] ??= new ItemLocation($relativePath, 1);
            array_push($crapHotspots, ...$fileHotspots);
            $items[$key] = isset($items[$key])
                ? $items[$key]->add($metrics)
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
            metadata: new SourceMetadata(
                itemLocations: $itemLocations,
                crapHotspots: $crapHotspots,
            ),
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

    /**
     * @return ?array{ItemMetrics, list<MethodHotspot>}
     */
    private function extractFileItem(SimpleXMLElement $fileNode, string $itemKey, string $relativePath): ?array
    {
        if (!isset($fileNode->metrics)) {
            return null;
        }

        $statements = (int) $fileNode->metrics['statements'];
        if ($statements === 0) {
            return null;
        }

        [$maxCrap, $hotspots, $methodHotspots] = $this->extractCrapMetrics($fileNode, $itemKey, $relativePath);

        return [
            new ItemMetrics(
                statements: $statements,
                covered: (int) $fileNode->metrics['coveredstatements'],
                maxCrap: $maxCrap,
                crapHotspots: $hotspots,
            ),
            $methodHotspots,
        ];
    }

    /**
     * @return array{?float, ?int, list<MethodHotspot>}
     */
    private function extractCrapMetrics(SimpleXMLElement $fileNode, string $itemKey, string $relativePath): array
    {
        $maxCrap = null;
        $hotspots = 0;
        $hasCrap = false;
        $methodHotspots = [];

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
                $methodName = trim((string) $lineNode['name']);
                $methodHotspots[] = new MethodHotspot(
                    itemKey: $itemKey,
                    methodName: $methodName !== '' ? $methodName : 'method',
                    path: $relativePath,
                    line: max(1, (int) $lineNode['num']),
                    value: $crap,
                );
            }
        }

        return $hasCrap ? [$maxCrap, $hotspots, $methodHotspots] : [null, null, []];
    }

    private function resolveItemKey(SimpleXMLElement $fileNode, string $relativePath): string
    {
        if (count($fileNode->class) === 1) {
            $className = trim((string) $fileNode->class[0]['name']);
            if ($className !== '') {
                return ltrim($className, '\\');
            }
        }

        return $relativePath;
    }

    private function resolveRelativePath(SimpleXMLElement $fileNode, ?string $normalizedRoot): string
    {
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
