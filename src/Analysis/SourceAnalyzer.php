<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use InvalidArgumentException;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpToken;
use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Finder\Finder;

final readonly class SourceAnalyzer
{
    private Parser $parser;

    public function __construct(
        private CyclomaticComplexityCalculator $cyclomaticCalculator = new CyclomaticComplexityCalculator(),
        private CognitiveComplexityCalculator $cognitiveCalculator = new CognitiveComplexityCalculator(),
        private TypeCoverageCalculator $typeCoverageCalculator = new TypeCoverageCalculator(),
        private NodeFinder $nodeFinder = new NodeFinder(),
        ?Parser $parser = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * @param list<string> $paths
     */
    public function analyze(array $paths, ?string $workspaceRoot = null): AnalysisResult
    {
        if ($paths === []) {
            throw new InvalidArgumentException('At least one source path must be provided.');
        }

        $normalizedRoot = $workspaceRoot !== null && $workspaceRoot !== ''
            ? rtrim(str_replace('\\', '/', $workspaceRoot), '/') . '/'
            : null;

        $files = $this->collectPhpFiles($paths, $workspaceRoot);

        $fileCount = 0;
        $classCount = 0;
        $totalMethods = 0;
        $totalNcloc = 0;
        $totalCyclomatic = 0;
        $maxCyclomatic = 0;
        $totalCognitive = 0;
        $maxCognitive = 0;
        $cognitiveHotspots = 0;

        /** @var array<string, array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}> $complexityAccum */
        $complexityAccum = [];
        /** @var array<string, TypeBucket> $typeItems */
        $typeItems = [];
        $projectTypes = TypeCoverageMetrics::empty();

        foreach ($files as $filePath) {
            $code = file_get_contents($filePath);
            if ($code === false) {
                throw new RuntimeException(sprintf('Failed to read PHP source file "%s".', $filePath));
            }

            $ast = $this->parseFile($code, $filePath);
            ++$fileCount;

            $ncloc = $this->countNcloc($code);
            $totalNcloc += $ncloc;

            $namedClasses = array_values(array_filter(
                $this->nodeFinder->findInstanceOf($ast, ClassLike::class),
                static fn (ClassLike $class): bool => $class->name !== null,
            ));
            $classCount += count($namedClasses);

            $key = $this->resolveItemKey($filePath, $namedClasses, $normalizedRoot);

            $fileMethods = 0;
            $fileCyclomaticTotal = 0;
            $fileCyclomaticMax = 0;
            $fileCognitiveTotal = 0;
            $fileCognitiveMax = 0;
            $fileCognitiveHotspots = 0;

            foreach ($this->nodeFinder->findInstanceOf($ast, ClassMethod::class) as $method) {
                if ($method->stmts === null) {
                    continue;
                }

                $cyclomatic = $this->cyclomaticCalculator->calculateMethod($method->stmts);
                $cognitive = $this->cognitiveCalculator->calculateMethod(
                    $method->stmts,
                    $method->name->toString(),
                    isMethod: true,
                );

                ++$fileMethods;
                $fileCyclomaticTotal += $cyclomatic;
                $fileCyclomaticMax = max($fileCyclomaticMax, $cyclomatic);
                $fileCognitiveTotal += $cognitive;
                $fileCognitiveMax = max($fileCognitiveMax, $cognitive);
                if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
                    ++$fileCognitiveHotspots;
                }
            }

            foreach ($this->nodeFinder->findInstanceOf($ast, Function_::class) as $function) {
                $cyclomatic = $this->cyclomaticCalculator->calculateMethod($function->stmts);
                $cognitive = $this->cognitiveCalculator->calculateMethod(
                    $function->stmts,
                    $function->namespacedName?->toString() ?? $function->name->toString(),
                    isMethod: false,
                );

                ++$fileMethods;
                $fileCyclomaticTotal += $cyclomatic;
                $fileCyclomaticMax = max($fileCyclomaticMax, $cyclomatic);
                $fileCognitiveTotal += $cognitive;
                $fileCognitiveMax = max($fileCognitiveMax, $cognitive);
                if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
                    ++$fileCognitiveHotspots;
                }
            }

            $totalMethods += $fileMethods;
            $totalCyclomatic += $fileCyclomaticTotal;
            $maxCyclomatic = max($maxCyclomatic, $fileCyclomaticMax);
            $totalCognitive += $fileCognitiveTotal;
            $maxCognitive = max($maxCognitive, $fileCognitiveMax);
            $cognitiveHotspots += $fileCognitiveHotspots;

            if ($fileMethods > 0 || $ncloc > 0) {
                $existing = $complexityAccum[$key] ?? [
                    'methods' => 0,
                    'ncloc' => 0,
                    'cyclomaticTotal' => 0,
                    'cyclomaticMax' => 0,
                    'cognitiveTotal' => 0,
                    'cognitiveMax' => 0,
                    'cognitiveHotspots' => 0,
                ];
                $complexityAccum[$key] = [
                    'methods' => $existing['methods'] + $fileMethods,
                    'ncloc' => $existing['ncloc'] + $ncloc,
                    'cyclomaticTotal' => $existing['cyclomaticTotal'] + $fileCyclomaticTotal,
                    'cyclomaticMax' => max($existing['cyclomaticMax'], $fileCyclomaticMax),
                    'cognitiveTotal' => $existing['cognitiveTotal'] + $fileCognitiveTotal,
                    'cognitiveMax' => max($existing['cognitiveMax'], $fileCognitiveMax),
                    'cognitiveHotspots' => $existing['cognitiveHotspots'] + $fileCognitiveHotspots,
                ];
            }

            $fileTypes = $this->typeCoverageCalculator->calculateFile($ast);
            $projectTypes = $projectTypes->add($fileTypes);

            if ($fileTypes->total > 0) {
                $fileBucket = new TypeBucket($fileTypes->typed, $fileTypes->total);
                $typeItems[$key] = isset($typeItems[$key])
                    ? $typeItems[$key]->add($fileBucket)
                    : $fileBucket;
            }
        }

        $complexityItems = [];
        foreach ($complexityAccum as $key => $acc) {
            $methods = $acc['methods'];
            $complexityItems[$key] = new ComplexityItemMetrics(
                methods: $methods,
                ncloc: $acc['ncloc'],
                cyclomatic: new ComplexityDistribution(
                    total: $acc['cyclomaticTotal'],
                    avg: $methods > 0 ? round($acc['cyclomaticTotal'] / $methods, 2) : 0.0,
                    max: $acc['cyclomaticMax'],
                ),
                cognitive: new ComplexityDistribution(
                    total: $acc['cognitiveTotal'],
                    avg: $methods > 0 ? round($acc['cognitiveTotal'] / $methods, 2) : 0.0,
                    max: $acc['cognitiveMax'],
                    hotspots: $acc['cognitiveHotspots'],
                ),
            );
        }
        ksort($complexityItems);

        $complexitySummary = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: $fileCount,
                classes: $classCount,
                methods: $totalMethods,
                ncloc: $totalNcloc,
                cyclomatic: new ComplexityDistribution(
                    total: $totalCyclomatic,
                    avg: $totalMethods > 0 ? round($totalCyclomatic / $totalMethods, 2) : 0.0,
                    max: $maxCyclomatic,
                ),
                cognitive: new ComplexityDistribution(
                    total: $totalCognitive,
                    avg: $totalMethods > 0 ? round($totalCognitive / $totalMethods, 2) : 0.0,
                    max: $maxCognitive,
                    hotspots: $cognitiveHotspots,
                ),
            ),
            items: $complexityItems,
        );

        ksort($typeItems);

        $typeSummary = new TypeCoverageSummary(
            project: $projectTypes,
            items: $typeItems,
        );

        return new AnalysisResult(
            complexity: $complexitySummary,
            types: $typeSummary,
        );
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function collectPhpFiles(array $paths, ?string $workspaceRoot): array
    {
        $collected = [];
        $baseDir = $workspaceRoot !== null && $workspaceRoot !== ''
            ? rtrim(str_replace('\\', '/', $workspaceRoot), '/')
            : null;

        foreach ($paths as $rawPath) {
            $candidate = str_replace('\\', '/', $rawPath);
            $resolved = ($baseDir !== null && !$this->isAbsolutePath($candidate))
                ? $baseDir . '/' . ltrim($candidate, '/')
                : $candidate;

            if (is_file($resolved)) {
                $real = realpath($resolved) ?: $resolved;
                $collected[str_replace('\\', '/', $real)] = true;
                continue;
            }

            if (is_dir($resolved)) {
                $finder = (new Finder())
                    ->files()
                    ->in($resolved)
                    ->name('*.php');

                if (!str_contains('/' . trim($candidate, '/') . '/', '/vendor/')) {
                    $finder->exclude('vendor');
                }

                foreach ($finder as $file) {
                    $real = $file->getRealPath() ?: $file->getPathname();
                    $collected[str_replace('\\', '/', $real)] = true;
                }
                continue;
            }

            throw new InvalidArgumentException(sprintf('Source path "%s" does not exist.', $rawPath));
        }

        $files = array_keys($collected);
        sort($files);

        return $files;
    }

    /**
     * @return list<Stmt>
     */
    private function parseFile(string $code, string $filePath): array
    {
        $stmts = $this->parser->parse($code);
        if ($stmts === null) {
            throw new RuntimeException(sprintf('Failed to parse PHP file "%s".', $filePath));
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        /** @var list<Stmt> $resolved */
        $resolved = $traverser->traverse($stmts);

        return $resolved;
    }

    private function countNcloc(string $code): int
    {
        $lines = [];
        foreach (PhpToken::tokenize($code) as $token) {
            if (in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
                continue;
            }

            $newlineCount = substr_count($token->text, "\n");
            for ($offset = 0; $offset <= $newlineCount; ++$offset) {
                $lines[$token->line + $offset] = true;
            }
        }

        return count($lines);
    }

    /**
     * @param list<ClassLike> $namedClasses
     */
    private function resolveItemKey(string $filePath, array $namedClasses, ?string $normalizedRoot): string
    {
        if (count($namedClasses) === 1) {
            $classNode = $namedClasses[0];
            $fqcn = trim($classNode->namespacedName?->toString() ?? $classNode->name?->toString() ?? '');
            if ($fqcn !== '') {
                return ltrim($fqcn, '\\');
            }
        }

        $normalizedPath = str_replace('\\', '/', $filePath);
        if ($normalizedRoot !== null) {
            $realRoot = realpath(rtrim($normalizedRoot, '/'));
            $realPrefix = $realRoot !== false ? rtrim(str_replace('\\', '/', $realRoot), '/') . '/' : null;

            if (str_starts_with($normalizedPath, $normalizedRoot)) {
                return substr($normalizedPath, strlen($normalizedRoot));
            }

            if ($realPrefix !== null && str_starts_with($normalizedPath, $realPrefix)) {
                return substr($normalizedPath, strlen($realPrefix));
            }
        }

        return $normalizedPath;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1;
    }
}
