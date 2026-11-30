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
        $projectAcc = $this->emptyComplexityAccumulator();
        /** @var array<string, array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}> $complexityAccum */
        $complexityAccum = [];
        /** @var array<string, TypeBucket> $typeItems */
        $typeItems = [];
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

            $key = $this->resolveItemKey($filePath, $namedClasses, $normalizedRoot);

            $fileAcc = $this->analyzeFileComplexity($ast, $this->countNcloc($code));
            $projectAcc = $this->mergeComplexityAccum($projectAcc, $fileAcc);

            if ($fileAcc['methods'] > 0 || $fileAcc['ncloc'] > 0) {
                $existing = $complexityAccum[$key] ?? $this->emptyComplexityAccumulator();
                $complexityAccum[$key] = $this->mergeComplexityAccum($existing, $fileAcc);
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
            project: new ComplexityProjectMetrics(
                files: $fileCount,
                classes: $classCount,
                methods: $projectAcc['methods'],
                ncloc: $projectAcc['ncloc'],
                cyclomatic: $this->buildDistribution($projectAcc['cyclomaticTotal'], $projectAcc['methods'], $projectAcc['cyclomaticMax']),
                cognitive: $this->buildDistribution($projectAcc['cognitiveTotal'], $projectAcc['methods'], $projectAcc['cognitiveMax'], $projectAcc['cognitiveHotspots']),
            ),
            items: $this->buildComplexityItems($complexityAccum),
        );

        ksort($typeItems);

        return new AnalysisResult(
            complexity: $complexitySummary,
            types: new TypeCoverageSummary(
                project: $projectTypes,
                items: $typeItems,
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
     * @return array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}
     */
    private function emptyComplexityAccumulator(int $ncloc = 0): array
    {
        return [
            'methods' => 0,
            'ncloc' => $ncloc,
            'cyclomaticTotal' => 0,
            'cyclomaticMax' => 0,
            'cognitiveTotal' => 0,
            'cognitiveMax' => 0,
            'cognitiveHotspots' => 0,
        ];
    }

    /**
     * @param list<Stmt> $ast
     *
     * @return array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}
     */
    private function analyzeFileComplexity(array $ast, int $ncloc): array
    {
        $acc = $this->emptyComplexityAccumulator($ncloc);

        foreach ($this->nodeFinder->findInstanceOf($ast, ClassMethod::class) as $method) {
            if ($method->stmts !== null) {
                $acc = $this->recordCallableScore($acc, $method->stmts, $method->name->toString(), isMethod: true);
            }
        }

        foreach ($this->nodeFinder->findInstanceOf($ast, Function_::class) as $function) {
            $name = $function->namespacedName?->toString() ?? $function->name->toString();
            $acc = $this->recordCallableScore($acc, $function->stmts, $name, isMethod: false);
        }

        return $acc;
    }

    /**
     * @param array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int} $acc
     * @param array<array-key, Stmt>                                                                                                                    $stmts
     *
     * @return array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}
     */
    private function recordCallableScore(array $acc, array $stmts, string $name, bool $isMethod): array
    {
        $cyclomatic = $this->cyclomaticCalculator->calculateMethod($stmts);
        $cognitive = $this->cognitiveCalculator->calculateMethod($stmts, $name, $isMethod);

        ++$acc['methods'];
        $acc['cyclomaticTotal'] += $cyclomatic;
        $acc['cyclomaticMax'] = max($acc['cyclomaticMax'], $cyclomatic);
        $acc['cognitiveTotal'] += $cognitive;
        $acc['cognitiveMax'] = max($acc['cognitiveMax'], $cognitive);
        if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
            ++$acc['cognitiveHotspots'];
        }

        return $acc;
    }

    /**
     * @param array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int} $target
     * @param array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int} $addition
     *
     * @return array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}
     */
    private function mergeComplexityAccum(array $target, array $addition): array
    {
        return [
            'methods' => $target['methods'] + $addition['methods'],
            'ncloc' => $target['ncloc'] + $addition['ncloc'],
            'cyclomaticTotal' => $target['cyclomaticTotal'] + $addition['cyclomaticTotal'],
            'cyclomaticMax' => max($target['cyclomaticMax'], $addition['cyclomaticMax']),
            'cognitiveTotal' => $target['cognitiveTotal'] + $addition['cognitiveTotal'],
            'cognitiveMax' => max($target['cognitiveMax'], $addition['cognitiveMax']),
            'cognitiveHotspots' => $target['cognitiveHotspots'] + $addition['cognitiveHotspots'],
        ];
    }

    /**
     * @param array<string, array{methods: int, ncloc: int, cyclomaticTotal: int, cyclomaticMax: int, cognitiveTotal: int, cognitiveMax: int, cognitiveHotspots: int}> $complexityAccum
     *
     * @return array<string, ComplexityItemMetrics>
     */
    private function buildComplexityItems(array $complexityAccum): array
    {
        $items = [];
        foreach ($complexityAccum as $key => $acc) {
            $items[$key] = new ComplexityItemMetrics(
                methods: $acc['methods'],
                ncloc: $acc['ncloc'],
                cyclomatic: $this->buildDistribution($acc['cyclomaticTotal'], $acc['methods'], $acc['cyclomaticMax']),
                cognitive: $this->buildDistribution($acc['cognitiveTotal'], $acc['methods'], $acc['cognitiveMax'], $acc['cognitiveHotspots']),
            );
        }

        ksort($items);

        return $items;
    }

    private function buildDistribution(int $total, int $methods, int $max, ?int $hotspots = null): ComplexityDistribution
    {
        return new ComplexityDistribution(
            total: $total,
            avg: $methods > 0 ? round($total / $methods, 2) : 0.0,
            max: $max,
            hotspots: $hotspots,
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
