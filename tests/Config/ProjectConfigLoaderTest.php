<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Config;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Config\ProjectConfig;
use Sebb\QualityNotes\Config\ProjectConfigLoader;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;

final class ProjectConfigLoaderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-config-test-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testReturnsEmptyConfigWhenDefaultFileDoesNotExist(): void
    {
        $config = (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);

        self::assertNull($config->clover);
        self::assertNull($config->source);
        self::assertNull($config->ref);
        self::assertNull($config->remote);
        self::assertNull($config->baseBranch);
        self::assertNull($config->strategy);
        self::assertNull($config->gitlabCodequality);
        self::assertNull($config->markdownOut);
        self::assertNull($config->baseDirectory);
        self::assertNull($config->resolveClover(null));
        self::assertSame('coverage.xml', $config->resolveBackfillClover(null));
        self::assertSame([], $config->resolveSource([]));
        self::assertSame(GitNotesStorage::DEFAULT_NOTES_REF, $config->resolveRef(null));
        self::assertSame('origin', $config->resolveRemote(null));
        self::assertNull($config->resolveBaseBranch(null));
        self::assertSame('origin/main', $config->resolveCompareBase(null, 'origin'));
        self::assertSame(BaselineResolutionStrategy::MergeBase, $config->resolveStrategy(null));
    }

    public function testLoadsDefaultConfigFileAndAppliesCliOverrides(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, json_encode([
            '$schema' => 'https://example.com/quality-notes.schema.json',
            'clover' => 'build/coverage.xml',
            'cloverRoot' => '/app',
            'source' => ['src', 'lib'],
            'ref' => 'custom-notes',
            'remote' => 'upstream',
            'baseBranch' => 'develop',
            'strategy' => 'direct',
            'gitlabCodequality' => 'build/gl-cq.json',
            'markdownOut' => 'build/report.md',
            'gates' => [
                'failUnder' => 85,
                'maxDrop' => 0.5,
                'maxCrap' => 25,
                'maxCognitiveComplexity' => 15,
                'maxComplexityIncrease' => 2,
                'minTypeCoverage' => 95.5,
                'maxTypeCoverageDrop' => 1,
                'newFileCoverageThreshold' => 70,
                'maxMixedTypes' => 2,
                'maxMixedTypesIncrease' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $config = (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
        $realBase = realpath($this->tempDir) ?: $this->tempDir;

        self::assertSame($realBase . '/build/coverage.xml', $config->resolveClover(null));
        self::assertSame('/cli/clover.xml', $config->resolveClover('/cli/clover.xml'));
        self::assertSame('/app', $config->resolveCloverRoot(null));
        self::assertSame('/build', $config->resolveCloverRoot('/build'));
        self::assertSame('build/coverage.xml', $config->resolveBackfillClover(null));
        self::assertSame('cli.xml', $config->resolveBackfillClover('cli.xml'));
        self::assertSame([$realBase . '/src', $realBase . '/lib'], $config->resolveSource([]));
        self::assertSame(['app'], $config->resolveSource(['app']));
        self::assertSame('custom-notes', $config->resolveRef(null));
        self::assertSame('cli-ref', $config->resolveRef('cli-ref'));
        self::assertSame('upstream', $config->resolveRemote(null));
        self::assertSame('origin', $config->resolveRemote('origin'));
        self::assertSame('develop', $config->resolveBaseBranch(null));
        self::assertSame('main', $config->resolveBaseBranch('main'));
        self::assertSame('upstream/develop', $config->resolveCompareBase(null, 'upstream'));
        self::assertSame('upstream/main', (new ProjectConfig())->resolveCompareBase(null, 'upstream'));
        self::assertSame('origin/release', $config->resolveCompareBase('origin/release', 'upstream'));
        self::assertSame(BaselineResolutionStrategy::Direct, $config->resolveStrategy(null));
        self::assertSame(BaselineResolutionStrategy::MergeBase, $config->resolveStrategy(BaselineResolutionStrategy::MergeBase));
        self::assertSame($realBase . '/build/gl-cq.json', $config->resolveGitlabCodequality(null));
        self::assertSame('/tmp/gl.json', $config->resolveGitlabCodequality('/tmp/gl.json'));
        self::assertSame($realBase . '/build/report.md', $config->resolveMarkdownOut(null));
        self::assertSame('/tmp/report.md', $config->resolveMarkdownOut('/tmp/report.md'));

        $defaultGates = $config->resolveGates(null, null, null, null, null, null, null, null);
        self::assertSame(85.0, $defaultGates->failUnder);
        self::assertSame(0.5, $defaultGates->maxDrop);
        self::assertSame(25.0, $defaultGates->maxCrap);
        self::assertSame(15, $defaultGates->maxCognitiveComplexity);
        self::assertSame(2, $defaultGates->maxComplexityIncrease);
        self::assertSame(95.5, $defaultGates->minTypeCoverage);
        self::assertSame(1.0, $defaultGates->maxTypeCoverageDrop);
        self::assertSame(70.0, $defaultGates->newFileCoverageThreshold);
        self::assertSame(2, $defaultGates->maxMixedTypes);
        self::assertSame(0, $defaultGates->maxMixedTypesIncrease);

        $overriddenGates = $config->resolveGates(90.0, 0.0, 30.0, 12, 0, 98.0, 0.0, 80.0, 0, 1);
        self::assertSame(90.0, $overriddenGates->failUnder);
        self::assertSame(0.0, $overriddenGates->maxDrop);
        self::assertSame(30.0, $overriddenGates->maxCrap);
        self::assertSame(12, $overriddenGates->maxCognitiveComplexity);
        self::assertSame(0, $overriddenGates->maxComplexityIncrease);
        self::assertSame(98.0, $overriddenGates->minTypeCoverage);
        self::assertSame(0.0, $overriddenGates->maxTypeCoverageDrop);
        self::assertSame(80.0, $overriddenGates->newFileCoverageThreshold);
        self::assertSame(0, $overriddenGates->maxMixedTypes);
        self::assertSame(1, $overriddenGates->maxMixedTypesIncrease);
    }

    public function testLoadsExplicitRelativeAndAbsoluteConfigPathsAndNullValues(): void
    {
        mkdir($this->tempDir . '/config', 0777, true);
        $relConfig = $this->tempDir . '/config/custom.json';
        file_put_contents($relConfig, json_encode([
            'clover' => '/abs/coverage.xml',
            'source' => null,
            'strategy' => null,
            'gates' => null,
        ], JSON_THROW_ON_ERROR));

        $loader = new ProjectConfigLoader();
        $fromRelative = $loader->load('config/custom.json', $this->tempDir);
        self::assertSame('/abs/coverage.xml', $fromRelative->resolveClover(null));
        self::assertSame([], $fromRelative->resolveSource([]));

        $fromAbsolute = $loader->load($relConfig);
        self::assertSame('/abs/coverage.xml', $fromAbsolute->resolveClover(null));
    }

    public function testThrowsForMissingExplicitConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist or is not readable');

        (new ProjectConfigLoader())->load('missing.json', $this->tempDir);
    }

    public function testThrowsForUnreadableConfigFile(): void
    {
        $path = $this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME;
        file_put_contents($path, '{}');
        chmod($path, 0000);

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('is not readable');

            (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
        } finally {
            chmod($path, 0644);
        }
    }

    public function testThrowsForInvalidJson(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, '{invalid');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid JSON in configuration file');

        (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
    }

    public function testThrowsForNonObjectRoot(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, '["src"]');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must contain a JSON object at the root');

        (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
    }

    public function testLoadForStorageFallsBackToWorkspaceRootOutsideGitRepository(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, '{"clover": "cov.xml"}');
        $storage = TestContainerFactory::createStorage($this->tempDir . '/nonexistent-workdir');

        $config = (new ProjectConfigLoader())->loadForStorage(null, $storage, $this->tempDir);
        $realBase = realpath($this->tempDir) ?: $this->tempDir;

        self::assertSame($realBase . '/cov.xml', $config->resolveClover(null));
    }

    public function testThrowsForUnknownTopLevelKey(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, '{"unknown": true}');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown key "unknown" in configuration');

        (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
    }

    public function testThrowsForUnknownGateKey(): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, '{"gates": {"bad-gate": 1}}');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown key "bad-gate" in gates');

        (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
    }

    #[DataProvider('provideInvalidFieldPayloads')]
    public function testRejectsInvalidFieldValues(string $json, string $expectedMessage): void
    {
        file_put_contents($this->tempDir . '/' . ProjectConfig::DEFAULT_FILENAME, $json);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new ProjectConfigLoader())->load(workspaceRoot: $this->tempDir);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidFieldPayloads(): iterable
    {
        yield 'empty clover string' => ['{"clover": ""}', 'Configuration key "clover"'];
        yield 'empty cloverRoot string' => ['{"cloverRoot": ""}', 'Configuration key "cloverRoot"'];
        yield 'relative cloverRoot' => ['{"cloverRoot": "app"}', 'must be an absolute path'];
        yield 'empty array root' => ['[]', 'must contain a JSON object at the root'];
        yield 'numeric key' => ['{"1": "src"}', 'Unknown key "1" in configuration'];
        yield 'empty array gates' => ['{"gates": []}', 'Configuration key "gates" in'];
        yield 'non-string ref' => ['{"ref": 123}', 'Configuration key "ref"'];
        yield 'empty source array' => ['{"source": []}', 'non-empty array of strings'];
        yield 'non-list source' => ['{"source": {"a": "src"}}', 'non-empty array of strings'];
        yield 'empty source entry' => ['{"source": [""]}', 'must contain only non-empty strings'];
        yield 'invalid strategy' => ['{"strategy": "invalid"}', 'must be "merge-base" or "direct"'];
        yield 'non-object gates' => ['{"gates": ["failUnder"]}', 'must be a JSON object'];
        yield 'non-numeric percentage' => ['{"gates": {"maxDrop": "0"}}', 'must be a number between 0 and 100'];
        yield 'percentage above 100' => ['{"gates": {"failUnder": 101}}', 'must be between 0 and 100'];
        yield 'negative percentage' => ['{"gates": {"maxDrop": -1}}', 'must be between 0 and 100'];
        yield 'non-numeric maxCrap' => ['{"gates": {"maxCrap": "30"}}', 'must be a non-negative number'];
        yield 'negative maxCrap' => ['{"gates": {"maxCrap": -0.1}}', 'must be greater than or equal to 0'];
        yield 'float cognitive complexity' => ['{"gates": {"maxCognitiveComplexity": 15.5}}', 'must be a non-negative integer'];
        yield 'negative complexity increase' => ['{"gates": {"maxComplexityIncrease": -1}}', 'must be a non-negative integer'];
        yield 'float maxMixedTypes' => ['{"gates": {"maxMixedTypes": 1.5}}', 'must be a non-negative integer'];
        yield 'negative maxMixedTypes' => ['{"gates": {"maxMixedTypes": -1}}', 'must be a non-negative integer'];
        yield 'negative maxMixedTypesIncrease' => ['{"gates": {"maxMixedTypesIncrease": -1}}', 'must be a non-negative integer'];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
