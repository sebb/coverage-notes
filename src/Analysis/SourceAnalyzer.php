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
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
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
        $projectAcc = new ComplexityAccumulator();
        /** @var array<string, ComplexityAccumulator> $complexityAccum */
        $complexityAccum = [];
        /** @var array<string, TypeBucket> $typeItems */
        $typeItems = [];
        /** @var array<string, ItemLocation> $itemLocations */
        $itemLocations = [];
        /** @var list<MethodHotspot> $cognitiveHotspots */
        $cognitiveHotspots = [];
        $projectTypes = TypeCoverageMetrics::empty();

        foreach ($files as $filePath) {
            $code = $this->readFile($filePath);
            $ast = $this->parseFile($code, $filePath);
            ++$fileCount;

            $namedClasses = array_values(array_filter(
                $this->nodeFinder->findInstanceOf($ast, ClassLike::class),
                static fn (ClassLike $class): bool => $class->name !== null,
            ));
            $classCount += count($namedClasses);

            $relativePath = $this->resolveRelativePath($filePath, $normalizedRoot);
            $key = $this->resolveItemKey($namedClasses, $relativePath);
            $classStartLine = count($namedClasses) === 1 ? max(1, $namedClasses[0]->getStartLine()) : 1;
            $itemLocations[$key] ??= new ItemLocation($relativePath, $classStartLine);

            [$fileAcc, $fileHotspots] = $this->analyzeFileComplexity($ast, $this->countNcloc($code), $key, $relativePath);
            $projectAcc = $projectAcc->add($fileAcc);
            array_push($cognitiveHotspots, ...$fileHotspots);

            if ($fileAcc->methods > 0 || $fileAcc->ncloc > 0) {
                $complexityAccum[$key] = ($complexityAccum[$key] ?? new ComplexityAccumulator())->add($fileAcc);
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

        $complexitySummary = new ComplexitySummary(
            project: $projectAcc->toProjectMetrics($fileCount, $classCount),
            items: $this->buildComplexityItems($complexityAccum),
        );

        ksort($typeItems);

        return new AnalysisResult(
            complexity: $complexitySummary,
            types: new TypeCoverageSummary(
                project: $projectTypes,
                items: $typeItems,
            ),
            metadata: new SourceMetadata(
                itemLocations: $itemLocations,
                cognitiveHotspots: $cognitiveHotspots,
            ),
        );
    }

    private function readFile(string $filePath): string
    {
        $code = file_get_contents($filePath);
        if ($code === false) {
            throw new RuntimeException(sprintf('Failed to read PHP source file "%s".', $filePath));
        }

        return $code;
    }

    /**
     * @param list<Stmt> $ast
     *
     * @return array{ComplexityAccumulator, list<MethodHotspot>}
     */
    private function analyzeFileComplexity(array $ast, int $ncloc, string $itemKey, string $relativePath): array
    {
        $acc = new ComplexityAccumulator(ncloc: $ncloc);
        $hotspots = [];

        foreach ($this->nodeFinder->findInstanceOf($ast, ClassMethod::class) as $method) {
            if ($method->stmts !== null) {
                $cyclomatic = $this->cyclomaticCalculator->calculateMethod($method->stmts);
                $cognitive = $this->cognitiveCalculator->calculateMethod($method->stmts, $method->name->toString(), isMethod: true);
                $acc = $acc->withCallable($cyclomatic, $cognitive);

                if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
                    $hotspots[] = new MethodHotspot(
                        itemKey: $itemKey,
                        methodName: $method->name->toString(),
                        path: $relativePath,
                        line: max(1, $method->getStartLine()),
                        value: (float) $cognitive,
                    );
                }
            }
        }

        foreach ($this->nodeFinder->findInstanceOf($ast, Function_::class) as $function) {
            $name = $function->namespacedName?->toString() ?? $function->name->toString();
            $cyclomatic = $this->cyclomaticCalculator->calculateMethod($function->stmts);
            $cognitive = $this->cognitiveCalculator->calculateMethod($function->stmts, $name, isMethod: false);
            $acc = $acc->withCallable($cyclomatic, $cognitive);

            if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
                $hotspots[] = new MethodHotspot(
                    itemKey: $itemKey,
                    methodName: $name,
                    path: $relativePath,
                    line: max(1, $function->getStartLine()),
                    value: (float) $cognitive,
                );
            }
        }

        return [$acc, $hotspots];
    }

    /**
     * @param array<string, ComplexityAccumulator> $complexityAccum
     *
     * @return array<string, ComplexityItemMetrics>
     */
    private function buildComplexityItems(array $complexityAccum): array
    {
        $items = array_map(
            static fn (ComplexityAccumulator $acc): ComplexityItemMetrics => $acc->toItemMetrics(),
            $complexityAccum,
        );

        ksort($items);

        return $items;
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
            foreach ($this->collectFromPath($rawPath, $baseDir) as $filePath) {
                $collected[$filePath] = true;
            }
        }

        $files = array_keys($collected);
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function collectFromPath(string $rawPath, ?string $baseDir): array
    {
        $candidate = str_replace('\\', '/', $rawPath);
        $resolved = ($baseDir !== null && !$this->isAbsolutePath($candidate))
            ? $baseDir . '/' . ltrim($candidate, '/')
            : $candidate;

        if (is_file($resolved)) {
            $real = realpath($resolved) ?: $resolved;

            return [str_replace('\\', '/', $real)];
        }

        if (!is_dir($resolved)) {
            throw new InvalidArgumentException(sprintf('Source path "%s" does not exist.', $rawPath));
        }

        $finder = (new Finder())
            ->files()
            ->in($resolved)
            ->name('*.php');

        if (!str_contains('/' . trim($candidate, '/') . '/', '/vendor/')) {
            $finder->exclude('vendor');
        }

        $files = [];
        foreach ($finder as $file) {
            $real = $file->getRealPath() ?: $file->getPathname();
            $files[] = str_replace('\\', '/', $real);
        }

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
    private function resolveItemKey(array $namedClasses, string $relativePath): string
    {
        if (count($namedClasses) === 1) {
            $classNode = $namedClasses[0];
            $fqcn = trim($classNode->namespacedName?->toString() ?? $classNode->name?->toString() ?? '');
            if ($fqcn !== '') {
                return ltrim($fqcn, '\\');
            }
        }

        return $relativePath;
    }

    private function resolveRelativePath(string $filePath, ?string $normalizedRoot): string
    {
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
