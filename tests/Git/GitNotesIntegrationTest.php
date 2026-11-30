<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Command\CompareCommand;
use Sebb\QualityNotes\Command\RecordCommand;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class GitNotesIntegrationTest extends TestCase
{
    private string $tempRootDir;
    private string $tempRemoteDir;
    private string $tempRepoDir;

    protected function setUp(): void
    {
        $this->tempRootDir = sys_get_temp_dir() . '/quality-notes-test-' . bin2hex(random_bytes(6));
        $this->tempRemoteDir = $this->tempRootDir . '/remote.git';
        $this->tempRepoDir = $this->tempRootDir . '/repo';

        mkdir($this->tempRemoteDir, 0777, true);
        mkdir($this->tempRepoDir, 0777, true);

        $this->runGit(['init', '--bare'], $this->tempRemoteDir);
        $this->runGit(['init', '-b', 'main']);
        $this->runGit(['config', 'user.name', 'Test User']);
        $this->runGit(['config', 'user.email', 'test@example.com']);
        $this->runGit(['remote', 'add', 'origin', $this->tempRemoteDir]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempRootDir)) {
            (new Process(['rm', '-rf', $this->tempRootDir]))->run();
        }
    }

    public function testRecordPushFetchAndCompareAcrossRemoteAndBranches(): void
    {
        // 1. Commit 1 on main (with coverage note: 80%) and push both branch and note to origin
        file_put_contents($this->tempRepoDir . '/file.txt', "commit 1\n");
        $this->runGit(['add', 'file.txt']);
        $this->runGit(['commit', '-m', 'Initial commit on main']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->tempRepoDir . '/coverage-1.xml';
        file_put_contents($clover1, $this->buildCloverXml(100, 80));

        $storage = new GitNotesStorage($this->tempRepoDir);
        $recordTester = new CommandTester(new RecordCommand(storage: $storage));
        $exitCode = $recordTester->execute([
            '--clover' => $clover1,
            '--workspace' => $this->tempRepoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $recordTester->getDisplay());

        // 2. Commit 2 on main with another note pushed (exercises fetch + merge -s ours on remote notes)
        file_put_contents($this->tempRepoDir . '/file.txt', "commit 2\n");
        $this->runGit(['add', 'file.txt']);
        $this->runGit(['commit', '-m', 'Second commit on main']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', 'origin', 'main']);

        $clover2 = $this->tempRepoDir . '/coverage-2.xml';
        file_put_contents($clover2, $this->buildCloverXml(100, 82));

        $exitCode2 = $recordTester->execute([
            '--clover' => $clover2,
            '--workspace' => $this->tempRepoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode2);

        // 3. Commit 3 on main WITHOUT a coverage note (simulating [skip ci] or docs commit)
        file_put_contents($this->tempRepoDir . '/file.txt', "commit 3\n");
        $this->runGit(['add', 'file.txt']);
        $this->runGit(['commit', '-m', 'Docs commit without coverage note']);
        $this->runGit(['push', 'origin', 'main']);

        // 4. Branch off main for a feature PR and verify walk-back + direct strategy
        $this->runGit(['checkout', '-b', 'feature/improve-tests']);
        file_put_contents($this->tempRepoDir . '/file.txt', "feature commit\n");
        $this->runGit(['add', 'file.txt']);
        $this->runGit(['commit', '-m', 'Add feature tests']);

        // Delete local notes ref so CompareCommand must fetch them from origin
        $this->runGit(['update-ref', '-d', 'refs/notes/quality']);

        // Without maxWalkBack, Commit 3 has no note so resolveBaseline(maxWalkBack: 0) returns null
        self::assertTrue($storage->fetchNotes());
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
        $cloverCurrent = $this->tempRepoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, $this->buildCloverXml(100, 85));

        $compareTester = new CommandTester(new CompareCommand(storage: $storage));
        $markdownExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--format' => 'markdown',
            '--max-drop' => '0',
            '--fail-under' => '80',
        ]);
        self::assertSame(Command::SUCCESS, $markdownExit);
        $markdownDisplay = $compareTester->getDisplay();
        self::assertStringContainsString('### 🟢 Coverage: 85.00% (+3.00%)', $markdownDisplay);
        self::assertStringContainsString('Up from 82.00% vs `', $markdownDisplay);
        self::assertStringContainsString('*(1 commit behind target)*', $markdownDisplay);

        $consoleExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
            '--format' => 'console',
        ]);
        self::assertSame(Command::SUCCESS, $consoleExit);
        self::assertStringContainsString('Overall Coverage: 82.00% ➔ 85.00%', $compareTester->getDisplay());

        $jsonExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => $commit1Sha,
            '--strategy' => 'direct',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
            '--format' => 'json',
        ]);
        self::assertSame(Command::SUCCESS, $jsonExit);
        $decodedJson = json_decode($compareTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedJson);
        self::assertSame($commit1Sha, $decodedJson['baseline_commit']);
        self::assertSame(5.0, $decodedJson['project_percentage_delta']);

        // 6. Verify --max-drop and --fail-under failures
        $cloverDropped = $this->tempRepoDir . '/coverage-dropped.xml';
        file_put_contents($cloverDropped, $this->buildCloverXml(100, 75));

        $dropExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
            '--max-drop' => '2.0',
        ]);
        self::assertSame(Command::FAILURE, $dropExit);
        self::assertStringContainsString('exceeds the maximum allowed drop', $compareTester->getDisplay());

        $failUnderExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
            '--fail-under' => '80.0',
        ]);
        self::assertSame(Command::FAILURE, $failUnderExit);
        self::assertStringContainsString('below the required minimum threshold', $compareTester->getDisplay());
    }

    public function testRecordAndCompareErrorPathsAndDryRun(): void
    {
        file_put_contents($this->tempRepoDir . '/file.txt', "init\n");
        $this->runGit(['add', 'file.txt']);
        $this->runGit(['commit', '-m', 'Init']);

        $clover = $this->tempRepoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(50, 40));

        $storage = new GitNotesStorage($this->tempRepoDir);
        $recordTester = new CommandTester(new RecordCommand(storage: $storage));

        // Missing collector option fails clearly
        $noCollectorRecordExit = $recordTester->execute([
            '--workspace' => $this->tempRepoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorRecordExit);
        self::assertStringContainsString('No metric inputs provided', $recordTester->getDisplay());

        // Dry run outputs JSON without touching git notes or emitting "empty"
        $dryExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--dry-run' => true,
        ]);
        self::assertSame(Command::SUCCESS, $dryExit);
        self::assertStringContainsString('"percentage": 80.0', $recordTester->getDisplay());
        self::assertStringNotContainsString('"empty"', $recordTester->getDisplay());
        self::assertNull($storage->readNote('HEAD'));

        // Recording coverage onto a commit with an existing unknown section preserves that section
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"complexity":{"max":7,"items":{}}}', 'HEAD']);
        $mergeExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mergeExit);
        $rawMergedNote = $this->runGit(['notes', '--ref=quality', 'show', 'HEAD']);
        self::assertStringContainsString('"items": {}', $rawMergedNote);
        $decodedMergedNote = json_decode($rawMergedNote, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedMergedNote);
        self::assertSame(['version', 'coverage', 'complexity'], array_keys($decodedMergedNote));

        // Recording onto a commit with an unsupported newer schema version fails cleanly without overwriting
        $v2Json = '{"version":2,"complexity":{"max":9}}';
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2Json, 'HEAD']);
        $v2RecordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $v2RecordExit);
        self::assertStringContainsString('unsupported schema version', $recordTester->getDisplay());
        self::assertSame($v2Json, $this->runGit(['notes', '--ref=quality', 'show', 'HEAD']));
        $this->runGit(['notes', '--ref=quality', 'remove', 'HEAD']);

        // Missing clover file fails cleanly
        $missingRecordExit = $recordTester->execute([
            '--clover' => $this->tempRepoDir . '/missing.xml',
            '--workspace' => $this->tempRepoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingRecordExit);

        // Invalid commit reference fails cleanly
        $badCommitExit = $recordTester->execute([
            '--clover' => $clover,
            '--commit' => 'nonexistent-ref',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $badCommitExit);
        self::assertStringContainsString('Could not resolve Git reference', $recordTester->getDisplay());

        // Compare without collector option or with missing clover file fails cleanly
        $compareTester = new CommandTester(new CompareCommand(storage: $storage));
        $noCollectorCompareExit = $compareTester->execute([
            '--workspace' => $this->tempRepoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorCompareExit);
        self::assertStringContainsString('No metric inputs provided', $compareTester->getDisplay());

        $missingCompareExit = $compareTester->execute([
            '--clover' => $this->tempRepoDir . '/missing.xml',
            '--workspace' => $this->tempRepoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingCompareExit);

        // Baseline resolution on nonexistent ref returns null
        self::assertNull($storage->resolveBaseline('nonexistent-branch', BaselineResolutionStrategy::Direct));

        // Pushing to nonexistent remote throws RuntimeException
        $this->expectException(RuntimeException::class);
        $storage->pushNotes(remote: 'nonexistent-remote');
    }

    public function testConcurrentNotePushesMergeSectionsAcrossClones(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "v1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);

        file_put_contents($this->tempRepoDir . '/app.txt', "v2\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        // Clone B shares the same remote and commits/notes state
        $cloneBDir = $this->tempRootDir . '/clone-b';
        $this->runGit(['clone', $this->tempRemoteDir, $cloneBDir], $this->tempRootDir);
        $this->runGit(['config', 'user.name', 'Clone B'], $cloneBDir);
        $this->runGit(['config', 'user.email', 'clone-b@example.com'], $cloneBDir);

        $storageA = new GitNotesStorage($this->tempRepoDir);
        $storageB = new GitNotesStorage($cloneBDir);

        // Clone A records coverage on Commit 1 and pushes
        $storageA->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );
        $storageA->pushNotes();

        // Clone B records coverage on Commit 1 (different blob) and Commit 2, then pushes without prior fetch
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 85))),
            $commit1Sha,
        );
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 90))),
            $commit2Sha,
        );
        $storageB->pushNotes();

        // Clone A fetches and verifies both Commit 1 (local-wins merge -> 85%) and Commit 2 (90%) are present
        self::assertTrue($storageA->fetchNotes());
        $note1 = $storageA->readNote($commit1Sha);
        $note2 = $storageA->readNote($commit2Sha);
        self::assertNotNull($note1?->coverage);
        self::assertNotNull($note2?->coverage);
        self::assertSame(85.0, $note1->coverage->project->percentage);
        self::assertSame(90.0, $note2->coverage->project->percentage);
    }

    public function testResolveBaselineWithRequiredSectionSkipsNonCoverageNotes(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "c1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1 with coverage']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);

        $storage = new GitNotesStorage($this->tempRepoDir);
        $storage->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );

        // Merge-base commit has a valid note without a coverage section
        file_put_contents($this->tempRepoDir . '/app.txt', "c2\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 2 complexity only']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"complexity":{"max":7}}', $commit2Sha]);
        $this->runGit(['push', '-u', 'origin', 'main']);

        $this->runGit(['checkout', '-b', 'feature/test']);
        file_put_contents($this->tempRepoDir . '/app.txt', "feature\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Feature commit']);

        // Without requiredSection, Commit 2 itself matches; with MetricSection::Coverage, walk-back skips Commit 2 to Commit 1
        $unfiltered = $storage->resolveBaseline('origin/main', BaselineResolutionStrategy::MergeBase);
        self::assertNotNull($unfiltered);
        self::assertSame($commit2Sha, $unfiltered->commitSha);
        self::assertSame(0, $unfiltered->commitsBehindTarget);

        $filtered = $storage->resolveBaseline(
            'origin/main',
            BaselineResolutionStrategy::MergeBase,
            requiredSection: MetricSection::Coverage,
        );
        self::assertNotNull($filtered);
        self::assertSame($commit1Sha, $filtered->commitSha);
        self::assertSame(1, $filtered->commitsBehindTarget);
        self::assertNotNull($filtered->snapshot->coverage);
        self::assertSame(80.0, $filtered->snapshot->coverage->project->percentage);
    }

    public function testFetchNotesPrefersValidRemoteNoteOverMalformedLocalNote(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "v1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        $storage = new GitNotesStorage($this->tempRepoDir);
        $storage->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );
        $storage->pushNotes();

        // Replace local note with malformed content
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', 'not-valid-json', $commit1Sha]);
        self::assertNull($storage->readNote($commit1Sha));

        self::assertTrue($storage->fetchNotes());
        $recovered = (new GitNotesStorage($this->tempRepoDir))->readNote($commit1Sha);
        self::assertNotNull($recovered?->coverage);
        self::assertSame(80.0, $recovered->coverage->project->percentage);
    }

    public function testPushNotesRetriesOnRaceAndAbortsOnNonRaceRejection(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "v1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);

        file_put_contents($this->tempRepoDir . '/app.txt', "v2\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        // Clone A creates a complexity-only note on Commit 1 and stages it in a temporary ref on origin
        $cloneADir = $this->tempRootDir . '/clone-a';
        $this->runGit(['clone', $this->tempRemoteDir, $cloneADir], $this->tempRootDir);
        $this->runGit(['config', 'user.name', 'Clone A'], $cloneADir);
        $this->runGit(['config', 'user.email', 'clone-a@example.com'], $cloneADir);
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"complexity":{"max":7}}', $commit1Sha], $cloneADir);
        $this->runGit(['push', 'origin', 'refs/notes/quality:refs/tmp/clone-a-notes'], $cloneADir);

        // One-shot pre-receive hook simulates Clone A winning the push race between Clone B's fetch and push
        $raceMarker = $this->tempRootDir . '/race-once.marker';
        file_put_contents($raceMarker, '1');
        $hookPath = $this->tempRemoteDir . '/hooks/pre-receive';
        file_put_contents($hookPath, <<<SH
        #!/bin/sh
        if [ -f "{$raceMarker}" ]; then
            rm -f "{$raceMarker}"
            git update-ref refs/notes/quality refs/tmp/clone-a-notes
            echo "error: failed to push some refs (non-fast-forward)" >&2
            exit 1
        fi
        exit 0
        SH);
        chmod($hookPath, 0755);

        $storageB = new GitNotesStorage($this->tempRepoDir);
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 88))),
            $commit1Sha,
        );
        $storageB->pushNotes();

        // Attempt 1 tripped the hook and deleted the marker; attempt 2 merged both sections and succeeded
        self::assertFileDoesNotExist($raceMarker);

        $storageA = new GitNotesStorage($cloneADir);
        self::assertTrue($storageA->fetchNotes());
        $rawMerged = $this->runGit(['notes', '--ref=quality', 'show', $commit1Sha], $cloneADir);
        $decodedMerged = json_decode($rawMerged, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedMerged);
        self::assertArrayHasKey('coverage', $decodedMerged);
        self::assertArrayHasKey('complexity', $decodedMerged);

        // Non-race rejection (e.g. protected ref) must fail immediately after 1 attempt without retrying
        $counterFile = $this->tempRootDir . '/reject-count.txt';
        file_put_contents($counterFile, '0');
        file_put_contents($hookPath, <<<SH
        #!/bin/sh
        count=\$(cat "{$counterFile}")
        echo \$((count + 1)) > "{$counterFile}"
        echo "! [remote rejected] refs/notes/quality -> refs/notes/quality (protected ref)" >&2
        exit 1
        SH);
        chmod($hookPath, 0755);

        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 92))),
            $commit2Sha,
        );

        try {
            $storageB->pushNotes();
            self::fail('Expected pushNotes() to throw RuntimeException on protected-ref rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('protected ref', $e->getMessage());
            self::assertSame('1', trim((string) file_get_contents($counterFile)));
        }
    }

    /**
     * @param list<string> $args
     */
    private function runGit(array $args, ?string $cwd = null): string
    {
        $process = new Process(['git', ...$args], $cwd ?? $this->tempRepoDir);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function buildCloverXml(int $statements, int $covered): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->tempRepoDir}/src/Service/DemoService.php">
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
