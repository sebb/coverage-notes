<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\ApplicationFactory;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiContextResolver;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Ci\GitHubCommentPublisher;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use Sebb\QualityNotes\Tests\Support\FixedGitNotesStorageFactory;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;

final class CiCommandTest extends TestCase
{
    private GitRepository $git;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-ci-command', withRemote: true);
        $this->setEnv([
            'GITLAB_CI' => null,
            'CI_DEFAULT_BRANCH' => null,
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => null,
            'CI_MERGE_REQUEST_IID' => null,
            'CI_COMMIT_BRANCH' => null,
            'CI_API_V4_URL' => null,
            'CI_PROJECT_ID' => null,
            'CI_PROJECT_URL' => null,
            'CI_SERVER_HOST' => null,
            'CI_PROJECT_PATH' => null,
            'CI_JOB_URL' => null,
            'CI_JOB_TOKEN' => null,
            'GITLAB_TOKEN' => null,
            'GITHUB_ACTIONS' => null,
            'GITHUB_BASE_REF' => null,
            'GITHUB_EVENT_NAME' => null,
            'GITHUB_REF_NAME' => null,
            'GITHUB_EVENT_PATH' => null,
            'GITHUB_PR_NUMBER' => null,
            'GITHUB_REF' => null,
            'GITHUB_REPOSITORY' => null,
            'GITHUB_API_URL' => null,
            'GITHUB_SERVER_URL' => null,
            'GITHUB_RUN_ID' => null,
            'GITHUB_STEP_SUMMARY' => null,
            'GH_TOKEN' => null,
            'GITHUB_TOKEN' => null,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv(sprintf('%s=%s', $key, $value));
                $_ENV[$key] = $value;
            }
        }
        $this->savedEnv = [];

        $this->git->cleanup();
    }

    public function testGitLabMergeRequestAutoFetchesBaseBranchAndPostsStickyComment(): void
    {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 1; } }\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, $this->buildCloverXml(100, 80));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Simulate a shallow/branch-only GitLab MR checkout in a separate clone
        $mrClone = $this->git->createClone('mr-clone');
        $this->git->runGit(['checkout', 'main'], $mrClone);
        $this->git->runGit(['checkout', '-b', 'feat/mr-change'], $mrClone);
        file_put_contents($mrClone . '/Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 2; } }\n");
        $this->git->runGit(['add', 'Sample.php'], $mrClone);
        $this->git->runGit(['commit', '-m', 'MR change'], $mrClone);
        $this->git->runGit(['update-ref', '-d', 'refs/remotes/origin/main'], $mrClone);
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality'], $mrClone);

        $mrClover = $mrClone . '/coverage.xml';
        file_put_contents($mrClover, $this->buildCloverXml(100, 85));

        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"id":17}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
            new MockResponse('{"id":501}', ['http_code' => 201]),
        ], $calls);

        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '15',
            'CI_COMMIT_BRANCH' => 'feat/mr-change',
            'CI_API_V4_URL' => 'https://gitlab.example.com/api/v4',
            'CI_PROJECT_ID' => '42',
            'GITLAB_TOKEN' => 'glpat-mr-token',
        ]);

        $ciStorage = TestContainerFactory::createStorage($mrClone);
        $ciTester = TestContainerFactory::createCommandTester('ci', $ciStorage, [
            CiHttpClient::class => $http,
        ]);

        $exitCode = $ciTester->execute([
            '--clover' => $mrClover,
            '--source' => [$mrClone . '/Sample.php'],
            '--workspace' => $mrClone,
            '--comment' => true,
            '--max-drop' => '0',
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Test Coverage:', $output);
        self::assertStringContainsString('85.00%', $output);
        self::assertStringContainsString('Posted MR #15 quality comment.', $output);
        self::assertStringNotContainsString('Recorded quality note on commit', $output);
        self::assertNull($ciStorage->readNote('HEAD'));
        self::assertCount(3, $calls);
    }

    public function testGitLabMergeRequestExportsCodeQualityReport(): void
    {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 1; } }\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, $this->buildCloverXml(100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/cq']);
        $headClover = $this->git->repoDir . '/head-coverage.xml';
        file_put_contents($headClover, $this->buildCloverXml(100, 75));

        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '99',
        ]);

        $cqPath = $this->git->rootDir . '/artifacts/gl-code-quality-report.json';
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $headClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--gitlab-codequality' => $cqPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFileExists($cqPath);
        /** @var list<array{check_name: string, severity: string, location: array{path: string, lines: array{begin: int}}}> $decoded */
        $decoded = json_decode((string) file_get_contents($cqPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded);
        self::assertSame('quality-notes/coverage-regression', $decoded[0]['check_name']);
        self::assertSame('major', $decoded[0]['severity']);
        self::assertSame('Sample.php', $decoded[0]['location']['path']);
        self::assertSame(3, $decoded[0]['location']['lines']['begin']);
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool, string}>
     */
    public static function recordModeReportingFlagCases(): iterable
    {
        yield 'gitlab-codequality' => [true, false, false, false, '--gitlab-codequality cannot be used with --mode=record.'];
        yield 'markdown-out' => [false, true, false, false, '--markdown-out cannot be used with --mode=record.'];
        yield 'comment' => [false, false, true, false, '--comment cannot be used with --mode=record.'];
        yield 'github-annotations' => [false, false, false, true, '--github-annotations cannot be used with --mode=record.'];
        yield 'all reporting flags' => [
            true,
            true,
            true,
            true,
            '--gitlab-codequality, --markdown-out, --comment, --github-annotations cannot be used with --mode=record.',
        ];
    }

    #[DataProvider('recordModeReportingFlagCases')]
    public function testCiRejectsCompareOnlyReportingFlagsInRecordMode(
        bool $withGitlabCodequality,
        bool $withMarkdownOut,
        bool $withComment,
        bool $withGithubAnnotations,
        string $expectedError,
    ): void {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\nfinal class Sample {}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add Sample']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(10, 10));

        $reportPath = $this->git->rootDir . '/record-mode-report.json';
        $markdownPath = $this->git->rootDir . '/record-mode-report.md';
        $input = [
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--no-push' => true,
        ];
        if ($withGitlabCodequality) {
            $input['--gitlab-codequality'] = $reportPath;
        }
        if ($withMarkdownOut) {
            $input['--markdown-out'] = $markdownPath;
        }
        if ($withComment) {
            $input['--comment'] = true;
        }
        if ($withGithubAnnotations) {
            $input['--github-annotations'] = true;
        }

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute($input, ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString($expectedError, $ciTester->getErrorOutput());
        self::assertFileDoesNotExist($reportPath);
        self::assertFileDoesNotExist($markdownPath);
        self::assertNull($storage->readNote('HEAD'));
    }

    public function testCiWarnsWhenGitLabCodeQualitySkipsNonRelativePaths(): void
    {
        file_put_contents($this->git->repoDir . '/README.md', "# Demo\n");
        $this->git->runGit(['add', 'README.md']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/outside-ci']);
        $outsideClover = $this->git->rootDir . '/outside-ci-clover.xml';
        file_put_contents($outsideClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/outside/Outside.php">
              <class name="App\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="5" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/outside-ci-report.json';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $outsideClover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame("[]\n", file_get_contents($reportPath));
        self::assertStringContainsString('Warning: Skipped 1 GitLab Code Quality finding(s) with non-repository-relative paths', $ciTester->getErrorOutput());
    }

    public function testCiUsesProjectConfigFileAndAllowsRecordModeWhenConfigHasReportOutputs(): void
    {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\nfinal class Sample {}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add Sample']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($baseClover, $this->buildCloverXml(100, 90));

        $configFile = $this->git->rootDir . '/ci-config.json';
        file_put_contents($configFile, json_encode([
            'clover' => $baseClover,
            'source' => [$this->git->repoDir . '/Sample.php'],
            'baseBranch' => 'main',
            'gitlabCodequality' => $this->git->rootDir . '/ci-artifacts/gl.json',
            'markdownOut' => $this->git->rootDir . '/ci-artifacts/report.md',
            'gates' => [
                'maxDrop' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // --mode=record warns when config defines report outputs and writes nothing
        $recordExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--push' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $recordExit);
        self::assertStringContainsString('Ignoring configured report output(s) (markdownOut, gitlabCodequality) in --mode=record.', $ciTester->getErrorOutput());
        self::assertFileDoesNotExist($this->git->rootDir . '/ci-artifacts/gl.json');
        self::assertFileDoesNotExist($this->git->rootDir . '/ci-artifacts/report.md');

        $this->git->runGit(['checkout', '-b', 'feat/ci-config']);
        file_put_contents($baseClover, $this->buildCloverXml(100, 80));

        // Compare mode reads config gates + report paths
        $failExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertFileExists($this->git->rootDir . '/ci-artifacts/gl.json');
        self::assertFileExists($this->git->rootDir . '/ci-artifacts/report.md');

        // CLI --max-drop overrides config
        $passExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--max-drop' => '20',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $passExit);
    }

    public function testActionYmlLeavesStrategyRefRemoteEmptySoConfigValuesApply(): void
    {
        $actionYml = file_get_contents(dirname(__DIR__, 2) . '/action.yml');
        self::assertIsString($actionYml);
        self::assertMatchesRegularExpression('/^\s+strategy:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertMatchesRegularExpression('/^\s+ref:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertMatchesRegularExpression('/^\s+remote:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('if [ -n "$STRATEGY" ]; then', $actionYml);
        self::assertStringContainsString('if [ -n "$NOTES_REF" ]; then', $actionYml);
        self::assertStringContainsString('if [ -n "$REMOTE" ]; then', $actionYml);

        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\nfinal class Sample {}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add Sample']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(100, 90));
        $configFile = $this->git->repoDir . '/custom.json';
        file_put_contents($configFile, json_encode([
            'clover' => 'coverage.xml',
            'ref' => 'action-custom-ref',
            'strategy' => 'direct',
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--no-push' => true,
        ]));

        self::assertNotNull($storage->readNote('HEAD', 'action-custom-ref'));
        self::assertNull($storage->readNote('HEAD', 'quality'));
    }

    public function testCiStripsForeignCloverRootForGitLabCodeQualityAndActionYmlExposesInput(): void
    {
        $actionYml = file_get_contents(dirname(__DIR__, 2) . '/action.yml');
        self::assertIsString($actionYml);
        self::assertMatchesRegularExpression('/^\s+clover-root:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('if [ -n "$CLOVER_ROOT" ]; then', $actionYml);

        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\nfinal class Sample {}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add Sample']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/ci-clover-root']);
        $foreignClover = $this->git->rootDir . '/ci-foreign-clover.xml';
        file_put_contents($foreignClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/Sample.php">
              <class name="Sample" namespace="global">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="2" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/ci-foreign-gl.json';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $foreignClover,
            '--workspace' => $this->git->repoDir,
            '--clover-root' => '/app',
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('', $ciTester->getErrorOutput());
        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded);
        self::assertSame('Sample.php', $decoded[0]['location']['path']);
    }

    public function testDockerfileMatchesProductionRuntimeRequirements(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('FROM php:8.4-cli-alpine', $dockerfile);
        self::assertStringContainsString('apk add --no-cache git ca-certificates', $dockerfile);
        self::assertStringContainsString("git config --system --add safe.directory '*'", $dockerfile);
        self::assertStringContainsString('memory_limit=-1', $dockerfile);
        self::assertStringContainsString('COPY --chmod=0755 build/quality-notes.phar /usr/local/bin/quality-notes', $dockerfile);
        self::assertStringContainsString('ENTRYPOINT ["quality-notes"]', $dockerfile);
    }

    public function testGitLabTemplateStructureAndPosixScriptArgumentForwarding(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2) . '/templates/quality-notes.yml');
        self::assertIsString($template);
        self::assertStringContainsString("\n---\n", $template);
        self::assertStringContainsString("entrypoint: ['']", $template);
        self::assertStringContainsString("GIT_DEPTH: '0'", $template);
        self::assertStringContainsString("when: always\n    reports:\n      codequality: \$[[ inputs.gitlab_codequality ]]", $template);

        $emptyDefaultInputs = [
            'clover_file',
            'clover_root',
            'source',
            'config',
            'base_branch',
            'strategy',
            'fail_under',
            'max_drop',
            'max_cognitive_complexity',
            'max_complexity_increase',
            'min_type_coverage',
            'max_type_coverage_drop',
            'max_crap',
            'new_file_coverage_threshold',
            'ref',
            'remote',
            'markdown_out',
        ];

        foreach ($emptyDefaultInputs as $inputName) {
            self::assertMatchesRegularExpression(
                sprintf('/^\s+%s:\n\s+type: string\n\s+default: \'\'/m', preg_quote($inputName, '/')),
                $template,
            );
        }

        self::assertSame(
            1,
            preg_match('/script:\n\s+- \|\n(?P<script>(?:\s{6,}.*\n)+)\s+artifacts:/', $template, $matches),
        );
        $rawScript = $matches['script'] ?? '';
        self::assertNotSame('', $rawScript);
        $script = preg_replace('/^ {6}/m', '', $rawScript);
        self::assertIsString($script);

        $stubBinDir = $this->git->rootDir . '/stub-bin';
        mkdir($stubBinDir, 0o777, true);
        $stubScript = <<<'SH'
#!/bin/sh
for arg in "$@"; do
  printf '%s\n' "$arg"
done
SH;
        file_put_contents($stubBinDir . '/quality-notes', $stubScript);
        chmod($stubBinDir . '/quality-notes', 0o755);

        // Create matching files for app/* in repoDir to verify set -f prevents glob expansion.
        mkdir($this->git->repoDir . '/app', 0o777, true);
        file_put_contents($this->git->repoDir . '/app/Foo.php', "<?php\n");

        $baseEnv = [
            'PATH' => $stubBinDir . ':' . (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
        ];

        // 1. Minimal/default inputs
        self::assertSame([
            'ci',
            '--mode=auto',
            '--provider=gitlab',
            '--push',
            '--gitlab-codequality=gl-code-quality-report.json',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'auto',
            'QN_CLOVER_FILE' => '',
            'QN_CLOVER_ROOT' => '',
            'QN_SOURCE' => '',
            'QN_CONFIG' => '',
            'QN_BASE_BRANCH' => '',
            'QN_STRATEGY' => '',
            'QN_FAIL_UNDER' => '',
            'QN_MAX_DROP' => '',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '',
            'QN_MAX_COMPLEXITY_INCREASE' => '',
            'QN_MIN_TYPE_COVERAGE' => '',
            'QN_MAX_TYPE_COVERAGE_DROP' => '',
            'QN_MAX_CRAP' => '',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '',
            'QN_REF' => '',
            'QN_REMOTE' => '',
            'QN_PUSH' => 'true',
            'QN_MR_COMMENT' => 'false',
            'QN_GITLAB_CODEQUALITY' => 'gl-code-quality-report.json',
            'QN_MARKDOWN_OUT' => '',
        ]));

        // 2. Full inputs with comma + newline source paths (with spaces & globs)
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=gitlab',
            '--strategy=direct',
            '--ref=custom-notes',
            '--remote=upstream',
            '--base-branch=develop',
            '--clover=coverage.xml',
            '--clover-root=/app',
            '--config=quality-notes.json',
            '--source=src',
            '--source=lib/my dir',
            '--source=app/*',
            '--no-push',
            '--comment',
            '--markdown-out=quality-report.md',
            '--gitlab-codequality=custom-gl.json',
            '--fail-under=80',
            '--max-drop=0',
            '--max-cognitive-complexity=15',
            '--max-complexity-increase=0',
            '--min-type-coverage=95',
            '--max-type-coverage-drop=0',
            '--max-crap=30',
            '--new-file-coverage-threshold=70',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'compare',
            'QN_CLOVER_FILE' => 'coverage.xml',
            'QN_CLOVER_ROOT' => '/app',
            'QN_SOURCE' => "src, lib/my dir\napp/*",
            'QN_CONFIG' => 'quality-notes.json',
            'QN_BASE_BRANCH' => 'develop',
            'QN_STRATEGY' => 'direct',
            'QN_FAIL_UNDER' => '80',
            'QN_MAX_DROP' => '0',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '15',
            'QN_MAX_COMPLEXITY_INCREASE' => '0',
            'QN_MIN_TYPE_COVERAGE' => '95',
            'QN_MAX_TYPE_COVERAGE_DROP' => '0',
            'QN_MAX_CRAP' => '30',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '70',
            'QN_REF' => 'custom-notes',
            'QN_REMOTE' => 'upstream',
            'QN_PUSH' => 'false',
            'QN_MR_COMMENT' => 'true',
            'QN_GITLAB_CODEQUALITY' => 'custom-gl.json',
            'QN_MARKDOWN_OUT' => 'quality-report.md',
        ]));

        // 3. Record mode omits --gitlab-codequality and --markdown-out and creates an empty Code Quality JSON placeholder
        self::assertSame([
            'ci',
            '--mode=record',
            '--provider=gitlab',
            '--push',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'record',
            'QN_CLOVER_FILE' => '',
            'QN_CLOVER_ROOT' => '',
            'QN_SOURCE' => '',
            'QN_CONFIG' => '',
            'QN_BASE_BRANCH' => '',
            'QN_STRATEGY' => '',
            'QN_FAIL_UNDER' => '',
            'QN_MAX_DROP' => '',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '',
            'QN_MAX_COMPLEXITY_INCREASE' => '',
            'QN_MIN_TYPE_COVERAGE' => '',
            'QN_MAX_TYPE_COVERAGE_DROP' => '',
            'QN_MAX_CRAP' => '',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '',
            'QN_REF' => '',
            'QN_REMOTE' => '',
            'QN_PUSH' => 'true',
            'QN_MR_COMMENT' => 'false',
            'QN_GITLAB_CODEQUALITY' => 'reports/gl-code-quality-report.json',
            'QN_MARKDOWN_OUT' => 'quality-report.md',
        ]));

        self::assertFileExists($this->git->repoDir . '/reports/gl-code-quality-report.json');
        self::assertSame("[]\n", file_get_contents($this->git->repoDir . '/reports/gl-code-quality-report.json'));
    }

    public function testGitLabDefaultBranchPushUsesEphemeralAuthorWithoutModifyingGitConfig(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'First commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/cov1.xml';
        file_put_contents($clover1, $this->buildCloverXml(100, 80));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Push a second commit from another clone and test in a clone with NO git author configured
        file_put_contents($this->git->repoDir . '/file.txt', "v2\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Second commit']);
        $this->git->runGit(['push', 'origin', 'main']);

        $ciClone = $this->git->createClone('ci-clone');
        $this->git->runGit(['checkout', 'main'], $ciClone);
        $this->git->runGit(['config', '--unset', 'user.name'], $ciClone);
        $this->git->runGit(['config', '--unset', 'user.email'], $ciClone);

        $clover2 = $ciClone . '/cov2.xml';
        file_put_contents($clover2, $this->buildCloverXml(100, 84));

        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_COMMIT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_IID' => null,
            'CI_JOB_TOKEN' => 'job-token-123',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ]);

        $ciStorage = TestContainerFactory::createStorage($ciClone);
        $ciTester = TestContainerFactory::createCommandTester('ci', $ciStorage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover2,
            '--workspace' => $ciClone,
            '--max-drop' => '0',
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Recorded quality note on commit', $output);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $output);

        // Ensure .git/config in ciClone was NOT mutated
        $localConfig = file_get_contents($ciClone . '/.git/config');
        self::assertIsString($localConfig);
        self::assertStringNotContainsString('gitlab-ci', $localConfig);

        // Verify pushed note is visible on remote via fresh storage fetch
        $storage->fetchNotes();
        $recorded = $storage->readNote('HEAD');
        self::assertNotNull($recorded);
        self::assertNotNull($recorded->coverage);
        self::assertSame(84.0, $recorded->coverage->project->percentage);
    }

    public function testGateFailurePreventsRecordingAndOutputsError(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Base commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/cov1.xml';
        file_put_contents($clover1, $this->buildCloverXml(100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        file_put_contents($this->git->repoDir . '/file.txt', "v2\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Regression commit']);
        $this->git->runGit(['push', 'origin', 'main']);

        $clover2 = $this->git->repoDir . '/cov2.xml';
        file_put_contents($clover2, $this->buildCloverXml(100, 70));

        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_COMMIT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_IID' => null,
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover2,
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Coverage dropped by 20.00%', $ciTester->getErrorOutput());
        self::assertNull($storage->readNote('HEAD'));
    }

    public function testGitHubPullRequestWritesMarkdownStepSummaryAndUpdatesComment(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Base commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/gh-pr']);
        file_put_contents($this->git->repoDir . '/file.txt', "v2\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'PR commit']);

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, $this->buildCloverXml(100, 88));
        $stepSummary = $this->git->rootDir . '/summary/step-summary.md';
        $markdownOut = $this->git->rootDir . '/reports/quality.md';

        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"github-actions[bot]"}', ['http_code' => 200]),
            new MockResponse(json_encode([
                ['id' => 301, 'user' => ['login' => 'github-actions[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse('{"id":301}', ['http_code' => 200]),
        ], $calls);

        $this->setEnv([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_PR_NUMBER' => '19',
            'GITHUB_REPOSITORY' => 'sebb/quality-notes',
            'GITHUB_STEP_SUMMARY' => $stepSummary,
            'GH_TOKEN' => 'ghp-token',
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage, [
            CiHttpClient::class => $http,
        ]);

        $exitCode = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--markdown-out' => $markdownOut,
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Updated PR #19 quality comment.', $output);
        self::assertFileExists($markdownOut);
        self::assertFileExists($stepSummary);
        self::assertStringContainsString('Test Coverage: 88.00%', (string) file_get_contents($markdownOut));
        self::assertStringContainsString('Test Coverage: 88.00%', (string) file_get_contents($stepSummary));
    }

    public function testCommentFailuresEmitNonFatalWarningsOnGitLabAndGitHub(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Base commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, $this->buildCloverXml(100, 88));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // GitLab missing token -> <comment>Warning: ...</comment>
        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '21',
            'CI_API_V4_URL' => 'https://gitlab.example.com/api/v4',
            'CI_PROJECT_ID' => '42',
            'GITLAB_TOKEN' => null,
        ]);

        $gitLabTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitGitLab = $gitLabTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitGitLab);
        self::assertStringContainsString('Warning: Missing GITLAB_TOKEN', $gitLabTester->getErrorOutput());

        // GitHub publisher exception -> ::warning::...
        $failingPublisher = new class implements CommentPublisherInterface {
            public function publish(CiContext $context, string $markdownReport): CommentAction
            {
                throw new RuntimeException('API unavailable');
            }
        };

        $this->setEnv([
            'GITLAB_CI' => null,
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_PR_NUMBER' => '22',
            'GITHUB_REPOSITORY' => 'sebb/quality-notes',
            'GH_TOKEN' => 'ghp-token',
        ]);

        $gitHubTester = TestContainerFactory::createCommandTester('ci', $storage, [
            GitHubCommentPublisher::class => $failingPublisher,
        ]);
        $exitGitHub = $gitHubTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitGitHub);
        self::assertStringContainsString('::warning::API unavailable', $gitHubTester->getErrorOutput());

        $builder = ContainerFactory::createBuilder();
        $builder->removeDefinition(GitHubCommentPublisher::class);
        $builder->removeAlias(GitNotesStorageFactoryInterface::class);
        $builder->setDefinition(
            GitNotesStorageFactoryInterface::class,
            (new Definition(FixedGitNotesStorageFactory::class))->setSynthetic(true)->setPublic(true),
        );
        $builder->compile();
        $builder->set(GitNotesStorageFactoryInterface::class, new FixedGitNotesStorageFactory($storage));

        $missingPublisherTester = new CommandTester(ApplicationFactory::create('test', $builder)->find('ci'));
        $exitMissingPublisher = $missingPublisherTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitMissingPublisher);
        self::assertStringContainsString('::warning::No comment publisher is configured for CI provider "github".', $missingPublisherTester->getErrorOutput());

        // Generic provider with --comment -> warning
        $this->setEnv([
            'GITHUB_ACTIONS' => null,
        ]);
        $genericTester = TestContainerFactory::createCommandTester('ci', $storage, [
            CiContextResolver::class => new CiContextResolver(),
        ]);
        // Generic has pullRequestId null so skipped silently; test explicit validation failure instead
        $invalidExit = $genericTester->execute([
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
            '--source' => [$this->git->repoDir],
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $invalidExit);
        self::assertStringContainsString('require --clover', $genericTester->getErrorOutput());
    }

    public function testRecordOnlyAndCompareOnlyModesAndSecretRedaction(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Base commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, $this->buildCloverXml(100, 91));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // --mode=record --no-push (with default --fetch) skips gate validation for compare-only flags
        $recordExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-push' => true,
            '--max-cognitive-complexity' => '10',
        ]);
        self::assertSame(Command::SUCCESS, $recordExit);
        self::assertStringContainsString('Recorded quality note on commit', $ciTester->getDisplay());
        self::assertStringNotContainsString('Pushed refs/notes/quality', $ciTester->getDisplay());

        // --base-branch=refs/heads/main normalizes full ref and resolves baseline
        $fullRefExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--provider' => 'generic',
            '--base-branch' => 'refs/heads/main',
            '--max-drop' => '0',
        ]);
        self::assertSame(Command::SUCCESS, $fullRefExit);
        self::assertStringContainsString('Test Coverage:', $ciTester->getDisplay());

        // Missing base branch MUST fail instead of silently disabling drop gates
        $missingBaseExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--provider' => 'generic',
            '--base-branch' => 'does-not-exist',
            '--max-drop' => '0',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $missingBaseExit);
        self::assertStringContainsString('Failed to fetch base branch "does-not-exist"', $ciTester->getErrorOutput());

        // --mode=compare with unreachable step summary emits non-fatal warning
        $this->setEnv([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_STEP_SUMMARY' => $this->git->repoDir,
        ]);
        $compareExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('Test Coverage:', $ciTester->getDisplay());
        self::assertStringContainsString('::warning::Failed to append quality report to step summary', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('Recorded quality note on commit', $ciTester->getDisplay());

        // --markdown-out pointing under an existing regular file fails cleanly
        $blockingFile = $this->git->rootDir . '/not-a-dir';
        file_put_contents($blockingFile, 'x');
        $badMarkdownExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--markdown-out' => $blockingFile . '/sub/report.md',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $badMarkdownExit);
        self::assertStringContainsString('Failed to create directory', $ciTester->getErrorOutput());

        // --markdown-out pointing to an existing directory fails on file_put_contents
        $dirWriteExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--markdown-out' => $this->git->rootDir,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $dirWriteExit);
        self::assertStringContainsString('Failed to write Markdown report', $ciTester->getErrorOutput());

        // GitNotesStorage remote helpers: getRemoteUrl & valid branch fetch
        self::assertNull($storage->getRemoteUrl('nonexistent-remote'));
        $storage->fetchBranchRef('refs/heads/main', 'origin');

        // Secret redaction in GitNotesStorage::fetchBranchRef & pushNotes failures
        $secret = 'tok+en/123';
        $encodedSecret = rawurlencode($secret);
        $remoteAuth = new GitRemoteAuth(
            remoteUrl: 'https://127.0.0.1:1/' . $encodedSecret . '/repo.git',
            authorizationHeader: 'Basic ' . base64_encode('gitlab-ci-token:' . $secret),
            secretToRedact: $secret,
        );
        try {
            $storage->fetchBranchRef('main', 'origin', $remoteAuth);
            self::fail('Expected fetchBranchRef failure.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($encodedSecret, $e->getMessage());
            self::assertStringNotContainsString($remoteAuth->authorizationHeader, $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
        }

        try {
            $storage->pushNotes('quality', 'origin', 1, null, $remoteAuth);
            self::fail('Expected pushNotes failure.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($encodedSecret, $e->getMessage());
            self::assertStringNotContainsString($remoteAuth->authorizationHeader, $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
        }
    }

    /**
     * @param array<string, string> $env
     *
     * @return list<string>
     */
    private function runPosixTemplateScript(string $script, array $env): array
    {
        $process = new Process(['/bin/sh', '-c', $script], $this->git->repoDir, $env);
        $process->mustRun();

        $output = trim($process->getOutput(), "\n");

        return $output === '' ? [] : explode("\n", $output);
    }

    /**
     * @param array<string, ?string> $values
     */
    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->savedEnv)) {
                $this->savedEnv[$key] = getenv($key);
            }

            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv(sprintf('%s=%s', $key, $value));
                $_ENV[$key] = $value;
            }
        }
    }

    private function buildCloverXml(int $statements, int $covered): string
    {
        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><coverage generated="1"><project timestamp="1"><file name="%s/Sample.php"><class name="Sample" namespace="global"><metrics complexity="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></class><metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></file><metrics files="1" loc="10" ncloc="10" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></project></coverage>',
            $this->git->repoDir,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
        );
    }

    /**
     * @return ArrayObject<int, array{method: string, url: string, body: ?string}>
     */
    private function newCallLog(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * @param list<MockResponse>                                                  $responses
     * @param ArrayObject<int, array{method: string, url: string, body: ?string}> $calls
     */
    private function createFakeCiHttpClient(array $responses, ArrayObject $calls): CiHttpClient
    {
        $queue = $responses;
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$queue, $calls): MockResponse {
            $calls[] = [
                'method' => $method,
                'url' => $url,
                'body' => is_string($options['body'] ?? null) ? $options['body'] : null,
            ];

            return array_shift($queue) ?? new MockResponse('No mock response configured.', ['http_code' => 500]);
        });

        return new CiHttpClient($mock);
    }

    public function testCiEnforcesMaxMixedTypesIncreaseGate(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Service.php', "<?php\nnamespace App;\nfinal class Service { public function f(mixed \$a): int { return 1; } }\n");
        $this->git->runGit(['add', 'src/Service.php']);
        $this->git->runGit(['commit', '-m', 'Base commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feature/mixed-regression']);
        file_put_contents($this->git->repoDir . '/src/Service.php', "<?php\nnamespace App;\nfinal class Service { public function f(mixed \$a, mixed \$b): mixed { return \$a; } }\n");
        $this->git->runGit(['add', 'src/Service.php']);
        $this->git->runGit(['commit', '-m', 'Add mixed types']);

        $this->setEnv([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
            '--no-push' => true,
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Mixed type declarations increased by 2 (from 1 to 3)', $ciTester->getDisplay());

        // Legacy baseline note without "mixed" skips --max-mixed-types-increase with a GitHub warning
        $legacyNote = json_encode([
            'version' => 1,
            'types' => [
                'project' => [
                    'typed' => 2,
                    'total' => 2,
                    'percentage' => 100.0,
                    'params' => ['typed' => 1, 'total' => 1, 'percentage' => 100.0],
                    'returns' => ['typed' => 1, 'total' => 1, 'percentage' => 100.0],
                    'properties' => ['typed' => 0, 'total' => 0, 'percentage' => 100.0],
                    'constants' => ['typed' => 0, 'total' => 0, 'percentage' => 100.0],
                ],
                'items' => [
                    'App\\Service' => ['typed' => 2, 'total' => 2, 'percentage' => 100.0],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyNote, 'origin/main']);

        $legacyExitCode = $ciTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
            '--no-push' => true,
        ]);

        self::assertSame(Command::SUCCESS, $legacyExitCode);
        self::assertStringContainsString('::warning::Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.', $ciTester->getDisplay());
    }

    public function testGitHubPullRequestEmitsAnnotationsEvenWhenGateFails(): void
    {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample {\n    public function run(): int { return 1; }\n}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, $this->buildCloverXml(100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/gh-annotations']);
        $headClover = $this->git->repoDir . '/head-coverage.xml';
        file_put_contents($headClover, sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><coverage generated="1"><project timestamp="1"><file name="%s/Sample.php"><class name="Sample" namespace="global"><metrics complexity="10" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="100" coveredstatements="75" elements="100" coveredelements="75"/></class><line num="4" type="method" name="run" complexity="10" crap="72.0" count="0"/><metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="100" coveredstatements="75" elements="100" coveredelements="75"/></file><metrics files="1" loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="100" coveredstatements="75" elements="100" coveredelements="75"/></project></coverage>',
            $this->git->repoDir,
        ));

        $this->setEnv([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $headClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        $stdout = $ciTester->getDisplay();
        self::assertStringContainsString('::error file=Sample.php,line=4,title=CRAP index hotspot::', $stdout);
        self::assertStringContainsString('::warning file=Sample.php,line=3,title=Coverage regression::', $stdout);
        self::assertStringContainsString('15.00%25', $stdout);
    }

    public function testCiWarnsAndSkipsGitHubAnnotationsOnNonGitHubProvider(): void
    {
        file_put_contents($this->git->repoDir . '/Sample.php', "<?php\nfinal class Sample {}\n");
        $this->git->runGit(['add', 'Sample.php']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(10, 10));

        $this->setEnv([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '7',
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Warning: Skipping --github-annotations because CI provider is "gitlab" (expected "github").', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('::warning', $ciTester->getDisplay());
        self::assertStringNotContainsString('::error', $ciTester->getDisplay());
    }

    public function testCiWarnsWhenGitHubAnnotationsSkipsNonRelativePathsAndEscapesWarnings(): void
    {
        file_put_contents($this->git->repoDir . '/README.md', "# Demo\n");
        $this->git->runGit(['add', 'README.md']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/outside-gh']);
        $outsideClover = $this->git->rootDir . '/outside-gh-clover.xml';
        file_put_contents($outsideClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/outside/Outside.php">
              <class name="App\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="5" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $badSummaryDir = $this->git->rootDir . "/100%dir\nline2";
        mkdir($badSummaryDir, 0777, true);

        $this->setEnv([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
            'GITHUB_STEP_SUMMARY' => $badSummaryDir,
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $outsideClover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $stderr = $ciTester->getErrorOutput();
        self::assertStringContainsString('::warning::Skipped 1 GitHub Actions annotation(s) with non-repository-relative paths (check --workspace or --clover-root).', $stderr);
        self::assertStringContainsString('::warning::Failed to append quality report to step summary', $stderr);
        self::assertStringContainsString('100%25dir%0Aline2', $stderr);
    }
}
