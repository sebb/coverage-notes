<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;

final class RecordAndCompareCommandTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-commands', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testRecordPushFetchAndCompareAcrossRemoteAndBranches(): void
    {
        // 1. Commit 1 on main (with coverage note: 80%) and push both branch and note to origin
        file_put_contents($this->git->repoDir . '/file.txt', "commit 1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Initial commit on main']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/coverage-1.xml';
        file_put_contents($clover1, $this->buildCloverXml(100, 80));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $exitCode = $recordTester->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $recordTester->getDisplay());

        // 2. Commit 2 on main with another note pushed
        file_put_contents($this->git->repoDir . '/file.txt', "commit 2\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Second commit on main']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', 'origin', 'main']);

        $clover2 = $this->git->repoDir . '/coverage-2.xml';
        file_put_contents($clover2, $this->buildCloverXml(100, 82));

        $exitCode2 = $recordTester->execute([
            '--clover' => $clover2,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode2);

        // 3. Commit 3 on main WITHOUT a coverage note (simulating [skip ci] or docs commit)
        file_put_contents($this->git->repoDir . '/file.txt', "commit 3\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Docs commit without coverage note']);
        $this->git->runGit(['push', 'origin', 'main']);

        // 4. Branch off main for a feature PR and verify walk-back + direct strategy
        $this->git->runGit(['checkout', '-b', 'feature/improve-tests']);
        file_put_contents($this->git->repoDir . '/file.txt', "feature commit\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Add feature tests']);

        // Delete local notes ref so CompareCommand must fetch them from origin
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality']);

        $storage->fetchNotes();
        self::assertNull($storage->resolveBaseline('origin/main', BaselineResolutionStrategy::MergeBase, maxWalkBack: 0));

        // Verify resolveBaseline walks back from Commit 3 (merge-base) to Commit 2
        $resolved = $storage->resolveBaseline(
            'origin/main',
            BaselineResolutionStrategy::MergeBase,
            requiredSection: MetricSection::Coverage,
        );
        self::assertNotNull($resolved);
        self::assertSame($commit2Sha, $resolved->commitSha);
        self::assertSame(1, $resolved->commitsBehindTarget);
        self::assertNotNull($resolved->snapshot->coverage);
        self::assertSame(82.0, $resolved->snapshot->coverage->project->percentage);

        // Verify direct strategy pointing directly at Commit 1
        $resolvedDirect = $storage->resolveBaseline($commit1Sha, BaselineResolutionStrategy::Direct);
        self::assertNotNull($resolvedDirect);
        self::assertSame($commit1Sha, $resolvedDirect->commitSha);
        self::assertSame(0, $resolvedDirect->commitsBehindTarget);
        self::assertNotNull($resolvedDirect->snapshot->coverage);
        self::assertSame(80.0, $resolvedDirect->snapshot->coverage->project->percentage);

        // 5. Compare current coverage (85%) against origin/main in markdown, console, and json formats
        $cloverCurrent = $this->git->repoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, $this->buildCloverXml(100, 85));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $markdownExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--max-drop' => '0',
            '--fail-under' => '80',
        ]);
        self::assertSame(Command::SUCCESS, $markdownExit);
        $markdownDisplay = $compareTester->getDisplay();
        self::assertStringContainsString('### 🟢 Test Coverage: 85.00% (+3.00%)', $markdownDisplay);
        self::assertStringContainsString('Up from 82.00% vs `', $markdownDisplay);
        self::assertStringContainsString('*(1 commit behind target)*', $markdownDisplay);

        $consoleExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'console',
        ]);
        self::assertSame(Command::SUCCESS, $consoleExit);
        self::assertStringContainsString('Test Coverage: 82.00% ➔ 85.00%', $compareTester->getDisplay());

        $jsonExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => $commit1Sha,
            '--strategy' => 'direct',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'json',
        ]);
        self::assertSame(Command::SUCCESS, $jsonExit);
        $decodedJson = json_decode($compareTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedJson);
        self::assertIsArray($decodedJson['coverage']);
        self::assertSame($commit1Sha, $decodedJson['coverage']['baseline_commit']);
        self::assertSame(5.0, $decodedJson['coverage']['project_percentage_delta']);

        // 6. Verify --max-drop and --fail-under failures
        $cloverDropped = $this->git->repoDir . '/coverage-dropped.xml';
        file_put_contents($cloverDropped, $this->buildCloverXml(100, 75));

        $dropExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '2.0',
        ]);
        self::assertSame(Command::FAILURE, $dropExit);
        self::assertStringContainsString('exceeds the maximum allowed drop', $compareTester->getDisplay());

        $failUnderExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--fail-under' => '80.0',
        ]);
        self::assertSame(Command::FAILURE, $failUnderExit);
        self::assertStringContainsString('below the required minimum threshold', $compareTester->getDisplay());
    }

    public function testRecordAndCompareErrorPathsAndDryRun(): void
    {
        file_put_contents($this->git->repoDir . '/file.txt', "init\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Init']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(50, 40));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // Missing collector option fails clearly
        $noCollectorRecordExit = $recordTester->execute([
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorRecordExit);
        self::assertStringContainsString('No metric inputs provided', $recordTester->getDisplay());

        // Dry run outputs JSON without touching git notes or emitting "empty"
        $dryExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--dry-run' => true,
        ]);
        self::assertSame(Command::SUCCESS, $dryExit);
        self::assertStringContainsString('"percentage": 80.0', $recordTester->getDisplay());
        self::assertStringNotContainsString('"empty"', $recordTester->getDisplay());
        self::assertNull($storage->readNote('HEAD'));

        // Recording coverage onto a commit with an existing unknown section preserves that section
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":3.5,"items":{}}}', 'HEAD']);
        $mergeExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mergeExit);
        $rawMergedNote = $this->git->runGit(['notes', '--ref=quality', 'show', 'HEAD']);
        self::assertStringContainsString('"items": {}', $rawMergedNote);
        $decodedMergedNote = json_decode($rawMergedNote, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedMergedNote);
        self::assertSame(['version', 'coverage', 'duplication'], array_keys($decodedMergedNote));

        // Recording onto a commit with an unsupported newer schema version fails cleanly without overwriting
        $v2Json = '{"version":2,"complexity":{"max":9}}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2Json, 'HEAD']);
        $v2RecordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $v2RecordExit);
        self::assertStringContainsString('unsupported schema version', $recordTester->getDisplay());
        self::assertSame($v2Json, $this->git->runGit(['notes', '--ref=quality', 'show', 'HEAD']));
        $this->git->runGit(['notes', '--ref=quality', 'remove', 'HEAD']);

        // Missing clover file fails cleanly
        $missingRecordExit = $recordTester->execute([
            '--clover' => $this->git->repoDir . '/missing.xml',
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingRecordExit);

        // Invalid commit reference fails cleanly
        $badCommitExit = $recordTester->execute([
            '--clover' => $clover,
            '--commit' => 'nonexistent-ref',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $badCommitExit);
        self::assertStringContainsString('Could not resolve Git reference', $recordTester->getDisplay());

        // Compare without collector option or with missing clover file fails cleanly
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $noCollectorCompareExit = $compareTester->execute([
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorCompareExit);
        self::assertStringContainsString('No metric inputs provided', $compareTester->getDisplay());

        $missingCompareExit = $compareTester->execute([
            '--clover' => $this->git->repoDir . '/missing.xml',
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingCompareExit);
    }

    public function testCommandsAbortWhenFetchNotesFails(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "init\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Init']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(10, 8));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $recordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $recordExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $recordTester->getDisplay());

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $compareExit = $compareTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $compareExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $compareTester->getDisplay());

        $historyTester = TestContainerFactory::createCommandTester('history', $storage);
        $historyExit = $historyTester->execute([
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $historyExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $historyTester->getDisplay());
    }

    public function testCompareSkipsUnsupportedFutureVersionAndOverwritesLegacyFlatNotesOnRecord(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1 v1 coverage']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $storage->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );

        file_put_contents($this->git->repoDir . '/app.txt', "v2\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 2 v2 note']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":2,"coverage":{"project":{"statements":100,"covered":95,"percentage":95.0}}}', $commit2Sha]);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // Compare against origin/main skips Commit 2's v2 note and falls back to Commit 1 (80%)
        $this->git->runGit(['checkout', '-b', 'feature/after-v2']);
        $cloverCurrent = $this->git->repoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, $this->buildCloverXml(100, 85));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $compareExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('Test Coverage: 80.00% ➔ 85.00%', $compareTester->getDisplay());

        // Legacy flat note on HEAD is ignored as baseline and overwritten by RecordCommand
        $this->git->runGit(['checkout', '--orphan', 'legacy-only']);
        file_put_contents($this->git->repoDir . '/app.txt', "legacy\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 3 legacy note']);
        $commit3Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $legacyJson = '{"project":{"statements":100,"covered":80,"percentage":80.0},"items":{},"version":1}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commit3Sha]);

        $noBaselineExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => $commit3Sha,
            '--strategy' => 'direct',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $noBaselineExit);
        self::assertStringContainsString('no baseline note found', $compareTester->getDisplay());

        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $recordExit = $recordTester->execute([
            '--clover' => $cloverCurrent,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $recordExit);
        $recorded = TestContainerFactory::createStorage($this->git->repoDir)->readNote($commit3Sha);
        self::assertNotNull($recorded?->coverage);
        self::assertSame(85.0, $recorded->coverage->project->percentage);
    }

    public function testRecordCompareAndQualityGatesWithSourceAnalysisAndCrap(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Worker.php', <<<'PHP'
        <?php

        namespace App;

        final class Worker
        {
            public function run(int $value): int
            {
                return $value + 1;
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Worker.php']);
        $this->git->runGit(['commit', '-m', 'Baseline Worker']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $cloverBase = $this->git->repoDir . '/clover-base.xml';
        file_put_contents($cloverBase, $this->buildCloverXmlWithCrap(100, 80, 12.0));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $baseRecordExit = $recordTester->execute([
            '--clover' => $cloverBase,
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $baseRecordExit);
        self::assertStringContainsString('cognitive max 0', $recordTester->getDisplay());

        // Feature branch degrades complexity, type coverage, and CRAP
        $this->git->runGit(['checkout', '-b', 'feature/regress']);
        file_put_contents($this->git->repoDir . '/src/Worker.php', <<<'PHP'
        <?php

        namespace App;

        final class Worker
        {
            public function run($value)
            {
                if ($value !== null) {
                    if ($value > 0) {
                        if ($value < 10) {
                            return $value;
                        }
                    }
                }

                return 0;
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Worker.php']);
        $this->git->runGit(['commit', '-m', 'Regress Worker']);

        $cloverCurr = $this->git->repoDir . '/clover-curr.xml';
        file_put_contents($cloverCurr, $this->buildCloverXmlWithCrap(100, 82, 42.0));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $mdExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mdExit);
        $md = $compareTester->getDisplay();
        self::assertStringContainsString('### 📊 Quality Summary', $md);
        self::assertStringContainsString('| 💩 Max CRAP | 12.00 | 42.00 (1 > 30) | 🔴 **+30.00** |', $md);
        self::assertStringContainsString('| 🧠 Cognitive Complexity |', $md);
        self::assertStringContainsString('| 🧩 Type Coverage | 100.00% | 0.00% (0/2) | 🔴 **-100.00%** |', $md);

        // Source-only compare works without --clover
        $sourceOnlyCompareExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyCompareExit);
        self::assertStringContainsString('Cognitive Complexity:', $compareTester->getDisplay());
        self::assertStringNotContainsString('Test Coverage:', $compareTester->getDisplay());

        // Mismatched quality gates without their corresponding collector fail cleanly
        $covGateWithoutCloverExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $covGateWithoutCloverExit);
        self::assertStringContainsString('require --clover', $compareTester->getDisplay());

        $astGateWithoutSourceExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-cognitive-complexity' => '5',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $astGateWithoutSourceExit);
        self::assertStringContainsString('require --source', $compareTester->getDisplay());

        // Source-only record works without --clover
        $sourceOnlyExit = $recordTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyExit);
        $featNote = TestContainerFactory::createStorage($this->git->repoDir)->readNote('HEAD');
        self::assertNotNull($featNote);
        self::assertNull($featNote->coverage);
        self::assertNotNull($featNote->complexity);
        self::assertNotNull($featNote->types);

        // Check all quality gates
        $gates = [
            ['--max-cognitive-complexity' => '5', 'expected' => 'Max cognitive complexity (6) exceeds'],
            ['--max-complexity-increase' => '3', 'expected' => 'Max cognitive complexity increased by 6'],
            ['--min-type-coverage' => '50', 'expected' => 'Type coverage (0.00%) is below'],
            ['--max-type-coverage-drop' => '10', 'expected' => 'Type coverage dropped by 100.00%'],
            ['--max-crap' => '30', 'expected' => 'Max CRAP index (42.00) exceeds'],
        ];

        foreach ($gates as $gate) {
            $args = [
                '--clover' => $cloverCurr,
                '--source' => ['src'],
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                '--no-fetch' => true,
            ];
            foreach ($gate as $key => $val) {
                if ($key !== 'expected') {
                    $args[$key] = $val;
                }
            }

            $gateExit = $compareTester->execute($args);
            self::assertSame(Command::FAILURE, $gateExit);
            self::assertStringContainsString($gate['expected'], $compareTester->getDisplay());
        }
    }

    public function testCompareNewFileCoverageThresholdHighlightsAndValidates(): void
    {
        mkdir($this->git->repoDir . '/src/Service', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Service/DemoService.php', "<?php\n");
        $this->git->runGit(['add', 'src/Service/DemoService.php']);
        $this->git->runGit(['commit', '-m', 'Baseline']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $cloverBase = $this->git->repoDir . '/clover-base.xml';
        file_put_contents($cloverBase, $this->buildCloverXml(100, 80));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $cloverBase,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feature/new-low-file']);

        $cloverWithNewFile = $this->git->repoDir . '/clover-new.xml';
        file_put_contents($cloverWithNewFile, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->git->repoDir}/src/Service/DemoService.php">
              <class name="App\\Service\\DemoService" namespace="App\\Service">
                <metrics statements="100" coveredstatements="80"/>
              </class>
              <metrics statements="100" coveredstatements="80"/>
            </file>
            <file name="{$this->git->repoDir}/src/Service/NewPartialService.php">
              <class name="App\\Service\\NewPartialService" namespace="App\\Service">
                <metrics statements="20" coveredstatements="10"/>
              </class>
              <metrics statements="20" coveredstatements="10"/>
            </file>
            <metrics statements="120" coveredstatements="90"/>
          </project>
        </coverage>
        XML);

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        $markdownExit = $compareTester->execute([
            '--clover' => $cloverWithNewFile,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $markdownExit);
        self::assertStringContainsString('⚠️ **New (low coverage)**', $compareTester->getDisplay());

        $consoleExit = $compareTester->execute([
            '--clover' => $cloverWithNewFile,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $consoleExit);
        self::assertStringContainsString('NEW (LOW)', $compareTester->getDisplay());

        foreach (['-1', '101'] as $invalidThreshold) {
            $invalidExit = $compareTester->execute([
                '--clover' => $cloverWithNewFile,
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                '--new-file-coverage-threshold' => $invalidThreshold,
                '--no-fetch' => true,
            ]);
            self::assertSame(Command::FAILURE, $invalidExit);
            self::assertStringContainsString('must be between 0 and 100', $compareTester->getDisplay());
        }

        $sourceOnlyExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $sourceOnlyExit);
        self::assertStringContainsString('require --clover', $compareTester->getDisplay());
    }

    public function testCompareExportsGitLabCodeQualityReportEvenWhenGateFails(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        $sourceFile = $this->git->repoDir . '/src/Worker.php';
        file_put_contents($sourceFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace App;
final class Worker {
    public function run(int $a, int $b, int $c, int $d): int {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        return 1;
                    }
                }
            }
        }
        return $a + $b + $c + $d;
    }
}
PHP);
        $this->git->runGit(['add', 'src/Worker.php']);
        $this->git->runGit(['commit', '-m', 'Add Worker']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-clover.xml';
        file_put_contents($baseClover, $this->buildCloverXmlWithCrap(20, 18, 5.0));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$sourceFile],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Feature branch drops coverage and introduces CRAP hotspot > 30
        $this->git->runGit(['checkout', '-b', 'feat/crap-drop']);
        $headClover = $this->git->repoDir . '/head-clover.xml';
        file_put_contents($headClover, $this->buildCloverXmlWithCrap(20, 10, 42.5));

        $reportPath = $this->git->rootDir . '/gl/gl-code-quality-report.json';
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $headClover,
            '--source' => [$sourceFile],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFileExists($reportPath);

        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($decoded);
        self::assertSame('src/Worker.php', $decoded[0]['location']['path']);

        // Write failure returns Command::FAILURE cleanly
        $writeFailExit = $compareTester->execute([
            '--clover' => $headClover,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $this->git->rootDir,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $writeFailExit);
        self::assertStringContainsString('Failed to write GitLab Code Quality report', $compareTester->getErrorOutput());
    }

    public function testCompareSkipsOutOfWorkspaceFilesInGitLabCodeQualityReport(): void
    {
        file_put_contents($this->git->repoDir . '/README.md', "# Demo\n");
        $this->git->runGit(['add', 'README.md']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $outsideDir = $this->git->rootDir . '/outside';
        mkdir($outsideDir, 0777, true);
        $outsideFile = $outsideDir . '/Outside.php';
        file_put_contents($outsideFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

final class Outside
{
    public function complex(int $a, int $b, int $c, int $d, int $e): int
    {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        if ($e > 0) {
                            return 1;
                        }
                    }
                }
            }
        }

        return 0;
    }
}
PHP);

        $outsideClover = $this->git->rootDir . '/outside-clover.xml';
        file_put_contents($outsideClover, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$outsideFile}">
              <class name="App\\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="9" type="method" name="complex" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/outside-report.json';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $outsideClover,
            '--source' => [$outsideDir],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFileExists($reportPath);
        self::assertSame("[]\n", file_get_contents($reportPath));
        self::assertStringContainsString('Warning: Skipped 1 GitLab Code Quality finding(s) with non-repository-relative paths', $compareTester->getErrorOutput());
    }

    public function testRecordAndCompareUseProjectConfigWithCliPrecedence(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        $sourceFile = $this->git->repoDir . '/src/DemoService.php';
        file_put_contents($sourceFile, "<?php\nnamespace App\\Service;\nfinal class DemoService {}\n");
        $this->git->runGit(['add', 'src/DemoService.php']);
        $this->git->runGit(['commit', '-m', 'Add DemoService']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/build/base.xml';
        mkdir($this->git->repoDir . '/build', 0777, true);
        file_put_contents($baseClover, $this->buildCloverXml(20, 18));

        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'build/base.xml',
            'source' => ['src'],
            'ref' => 'team-quality',
            'baseBranch' => 'main',
            'strategy' => 'merge-base',
            'gitlabCodequality' => 'build/gl-report.json',
            'gates' => [
                'maxDrop' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertNotNull($storage->readNote('HEAD', 'team-quality'));

        $this->git->runGit(['checkout', '-b', 'feat/config-test']);
        $headClover = $this->git->repoDir . '/build/head.xml';
        file_put_contents($headClover, $this->buildCloverXml(20, 10));

        // Discovered quality-notes.json enforces max-drop=0 and writes gitlab-codequality
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $failExit = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertStringContainsString('exceeds the maximum allowed drop of 0.00%', $compareTester->getErrorOutput());
        self::assertFileExists($this->git->repoDir . '/build/gl-report.json');

        // CLI --max-drop overrides config gates.max-drop
        $passExit = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '50',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $passExit);

        // Invalid explicit --config fails cleanly
        $badConfigExit = $compareTester->execute([
            '--config' => 'nonexistent.json',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $badConfigExit);
        self::assertStringContainsString('does not exist or is not readable', $compareTester->getErrorOutput());
    }

    public function testDiscoversRepoRootConfigFromSubdirectoryAndResolvesSubdirectoryConfigSources(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        mkdir($this->git->repoDir . '/build', 0777, true);
        mkdir($this->git->repoDir . '/config', 0777, true);

        file_put_contents($this->git->repoDir . '/src/DemoService.php', "<?php\nnamespace App\\Service;\nfinal class DemoService {}\n");
        $this->git->runGit(['add', 'src/DemoService.php']);
        $this->git->runGit(['commit', '-m', 'Add DemoService']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        file_put_contents($this->git->repoDir . '/build/base.xml', $this->buildCloverXml(20, 18));
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'build/base.xml',
            'source' => ['src'],
            'baseBranch' => 'main',
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $originalCwd = getcwd();
        self::assertIsString($originalCwd);

        try {
            // Running from a subdirectory without --workspace still discovers repo-root quality-notes.json
            chdir($this->git->repoDir . '/src');
            self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
                '--no-fetch' => true,
            ]));
            self::assertNotNull($storage->readNote('HEAD'));

            $this->git->runGit(['checkout', '-b', 'feat/subdir-config']);
            file_put_contents($this->git->repoDir . '/build/head.xml', $this->buildCloverXml(20, 16));

            $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
            $subdirDefaultExit = $compareTester->execute([
                '--no-fetch' => true,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(Command::SUCCESS, $subdirDefaultExit);
            self::assertStringContainsString('Test Coverage:', $compareTester->getDisplay());

            // Subdirectory config with relative clover and source paths resolves both against the config directory
            file_put_contents($this->git->repoDir . '/config/sub.json', json_encode([
                'clover' => '../build/head.xml',
                'source' => ['../src'],
                'baseBranch' => 'main',
                'gates' => ['maxDrop' => 0],
            ], JSON_THROW_ON_ERROR));

            chdir($this->git->repoDir . '/config');
            $subdirExplicitExit = $compareTester->execute([
                '--config' => 'sub.json',
                '--workspace' => $this->git->repoDir,
                '--no-fetch' => true,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(Command::FAILURE, $subdirExplicitExit);
            self::assertStringContainsString('exceeds the maximum allowed drop of 0.00%', $compareTester->getErrorOutput());
        } finally {
            chdir($originalCwd);
        }
    }

    public function testRecordAndCompareStripForeignCloverRootForGitLabCodeQuality(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/helpers.php', "<?php\nfunction helper(): int { return 1; }\n");
        $this->git->runGit(['add', 'src/helpers.php']);
        $this->git->runGit(['commit', '-m', 'Add helpers']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->rootDir . '/foreign-base.xml';
        file_put_contents($baseClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/helpers.php">
              <line num="2" type="method" name="helper" complexity="1" crap="1.0" count="1"/>
              <metrics statements="10" coveredstatements="10"/>
            </file>
            <metrics statements="10" coveredstatements="10"/>
          </project>
        </coverage>
        XML);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--clover-root' => '/app',
            '--push' => true,
        ]));
        $recorded = $storage->readNote('HEAD');
        self::assertNotNull($recorded?->coverage);
        self::assertArrayHasKey('src/helpers.php', $recorded->coverage->items);

        $this->git->runGit(['checkout', '-b', 'feat/foreign-clover']);
        $headClover = $this->git->rootDir . '/foreign-head.xml';
        file_put_contents($headClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/helpers.php">
              <line num="2" type="method" name="helper" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="5"/>
            </file>
            <metrics statements="10" coveredstatements="5"/>
          </project>
        </coverage>
        XML);

        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'cloverRoot' => '/app',
            'source' => ['src'],
            'baseBranch' => 'main',
        ], JSON_THROW_ON_ERROR));

        $reportPath = $this->git->rootDir . '/foreign-gl.json';
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('', $compareTester->getErrorOutput());
        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($decoded);
        foreach ($decoded as $finding) {
            self::assertSame('src/helpers.php', $finding['location']['path']);
        }
    }

    public function testCompareEnforcesMaxMixedTypesAndMaxMixedTypesIncreaseGates(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function run(mixed $a): int
            {
                return $a !== null ? 1 : 0;
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Sample.php']);
        $this->git->runGit(['commit', '-m', 'Base with 1 mixed']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feature/add-mixed']);
        file_put_contents($this->git->repoDir . '/src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function run(mixed $a, mixed $b): mixed
            {
                return $a ?? $b;
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add more mixed types']);

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        // Passes when within thresholds
        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types' => '3',
            '--max-mixed-types-increase' => '2',
            '--no-fetch' => true,
        ]));

        // Fails --max-mixed-types
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types' => '2',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Mixed type declarations (3) exceed the maximum allowed threshold of 2.', $compareTester->getDisplay());

        // Fails --max-mixed-types-increase
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Mixed type declarations increased by 2 (from 1 to 3), which exceeds the maximum allowed increase of 0.', $compareTester->getDisplay());

        // Fails validation when negative
        foreach (['--max-mixed-types', '--max-mixed-types-increase'] as $flag) {
            self::assertSame(Command::FAILURE, $compareTester->execute([
                '--source' => ['src'],
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                $flag => '-1',
                '--no-fetch' => true,
            ]));
            self::assertStringContainsString('must be greater than or equal to 0', $compareTester->getDisplay());
        }

        // Fails validation without --source
        $clover = $this->git->repoDir . '/clover.xml';
        file_put_contents($clover, $this->buildCloverXml(10, 10));
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--clover' => $clover,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('require --source', $compareTester->getDisplay());

        // Legacy baseline note without "mixed" skips --max-mixed-types-increase with a warning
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
                    'App\\Sample' => ['typed' => 2, 'total' => 2, 'percentage' => 100.0],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyNote, 'origin/main']);

        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.', $compareTester->getDisplay());
    }

    private function buildCloverXmlWithCrap(int $statements, int $covered, float $crap): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->git->repoDir}/src/Worker.php">
              <class name="App\\Worker" namespace="App">
                <metrics statements="{$statements}" coveredstatements="{$covered}"/>
              </class>
              <line num="7" type="method" name="run" complexity="4" crap="{$crap}" count="1"/>
              <metrics statements="{$statements}" coveredstatements="{$covered}"/>
            </file>
            <metrics statements="{$statements}" coveredstatements="{$covered}"/>
          </project>
        </coverage>
        XML;
    }

    private function buildCloverXml(int $statements, int $covered): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->git->repoDir}/src/Service/DemoService.php">
              <class name="App\\Service\\DemoService" namespace="App\\Service">
                <metrics statements="{$statements}" coveredstatements="{$covered}"/>
              </class>
              <metrics statements="{$statements}" coveredstatements="{$covered}"/>
            </file>
            <metrics statements="{$statements}" coveredstatements="{$covered}"/>
          </project>
        </coverage>
        XML;
    }
}
