<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Command\CompareCommand;
use Sebb\QualityNotes\Command\HistoryCommand;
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
        self::assertIsArray($decodedJson['coverage']);
        self::assertSame($commit1Sha, $decodedJson['coverage']['baseline_commit']);
        self::assertSame(5.0, $decodedJson['coverage']['project_percentage_delta']);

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
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":3.5,"items":{}}}', 'HEAD']);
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
        self::assertSame(['version', 'coverage', 'duplication'], array_keys($decodedMergedNote));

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
        $this->runGit(['commit', '-m', 'Commit 2 non-coverage note']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":2.0}}', $commit2Sha]);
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

        // Clone A creates a non-coverage note on Commit 1 and stages it in a temporary ref on origin
        $cloneADir = $this->tempRootDir . '/clone-a';
        $this->runGit(['clone', $this->tempRemoteDir, $cloneADir], $this->tempRootDir);
        $this->runGit(['config', 'user.name', 'Clone A'], $cloneADir);
        $this->runGit(['config', 'user.email', 'clone-a@example.com'], $cloneADir);
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":2.0}}', $commit1Sha], $cloneADir);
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
        self::assertArrayHasKey('duplication', $decodedMerged);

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

    public function testRecordNoteRejectsUnsupportedIncomingVersionsWithoutExistingNote(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "v1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);

        $storage = new GitNotesStorage($this->tempRepoDir);

        foreach ([0, 2] as $unsupportedVersion) {
            try {
                $storage->recordNote(new QualitySnapshot(version: $unsupportedVersion), $commit1Sha);
                self::fail(sprintf('Expected RuntimeException for unsupported version %d.', $unsupportedVersion));
            } catch (RuntimeException $e) {
                self::assertStringContainsString('unsupported schema version', $e->getMessage());
            }

            self::assertNull($storage->readNote($commit1Sha));
        }
    }

    public function testFetchNotesHandlesFutureVersionConflictsSafelyAndCompareFallsBack(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "v1\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1 v1 coverage']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);

        $storageA = new GitNotesStorage($this->tempRepoDir);
        $storageA->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );

        file_put_contents($this->tempRepoDir . '/app.txt', "v2\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        // Clone B pushes v1 coverage on Commit 1 and v2 note on Commit 2
        $cloneBDir = $this->tempRootDir . '/clone-v2';
        $this->runGit(['clone', $this->tempRemoteDir, $cloneBDir], $this->tempRootDir);
        $this->runGit(['config', 'user.name', 'Clone V2'], $cloneBDir);
        $this->runGit(['config', 'user.email', 'clone-v2@example.com'], $cloneBDir);

        $storageB = new GitNotesStorage($cloneBDir);
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );
        $storageB->pushNotes();

        $v2RemoteJson = '{"version":2,"coverage":{"project":{"statements":100,"covered":95,"percentage":95.0}},"complexity":{"max":4}}';
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2RemoteJson, $commit2Sha], $cloneBDir);
        $this->runGit(['push', 'origin', 'refs/notes/quality'], $cloneBDir);

        // Local repo has a conflicting v1 note on Commit 2 (v1/v2 conflict): fetchNotes() must succeed and preserve remote v2
        $storageA->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 70))),
            $commit2Sha,
        );
        self::assertTrue($storageA->fetchNotes());
        self::assertEquals(
            json_decode($v2RemoteJson, true, 512, JSON_THROW_ON_ERROR),
            json_decode($this->runGit(['notes', '--ref=quality', 'show', $commit2Sha]), true, 512, JSON_THROW_ON_ERROR),
        );

        // Compare against origin/main succeeds, skips Commit 2's v2 note, and uses Commit 1 (80%) as baseline
        $this->runGit(['checkout', '-b', 'feature/after-v2']);
        $cloverCurrent = $this->tempRepoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, $this->buildCloverXml(100, 85));

        $compareTester = new CommandTester(new CompareCommand(storage: $storageA));
        $compareExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--format' => 'console',
        ]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('Overall Coverage: 80.00% ➔ 85.00%', $compareTester->getDisplay());

        // v2/v2 conflict (different v2 blobs locally and on remote) also syncs cleanly without throwing
        $v2LocalJson = '{"version":2,"complexity":{"max":8}}';
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2LocalJson, $commit2Sha]);
        self::assertTrue($storageA->fetchNotes());
        self::assertSame($v2LocalJson, $this->runGit(['notes', '--ref=quality', 'show', $commit2Sha]));
    }

    public function testCommandsAbortWhenFetchNotesFails(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "init\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Init']);

        $clover = $this->tempRepoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(10, 8));

        $storage = new GitNotesStorage($this->tempRepoDir);

        $recordTester = new CommandTester(new RecordCommand(storage: $storage));
        $recordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $recordExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $recordTester->getDisplay());

        $compareTester = new CommandTester(new CompareCommand(storage: $storage));
        $compareExit = $compareTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $compareExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $compareTester->getDisplay());

        $historyTester = new CommandTester(new HistoryCommand($storage));
        $historyExit = $historyTester->execute([
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $historyExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $historyTester->getDisplay());
    }

    public function testLegacyFlatNotesAreIgnoredOnReadAndReplacedOnRecordOrFetch(): void
    {
        file_put_contents($this->tempRepoDir . '/app.txt', "init\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        $legacyJson = '{"project":{"statements":100,"covered":80,"percentage":80.0},"items":{},"version":1}';
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commit1Sha]);

        $storage = new GitNotesStorage($this->tempRepoDir);
        self::assertNull($storage->readNote($commit1Sha));

        $clover = $this->tempRepoDir . '/coverage.xml';
        file_put_contents($clover, $this->buildCloverXml(100, 85));

        // Compare treats legacy baseline note as missing
        $compareTester = new CommandTester(new CompareCommand(storage: $storage));
        $compareExit = $compareTester->execute([
            '--clover' => $clover,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('no baseline note found', $compareTester->getDisplay());

        // Remote has valid sectioned note on Commit 1 while local still has legacy note: fetchNotes() adopts remote
        $cloneBDir = $this->tempRootDir . '/clone-sectioned';
        $this->runGit(['clone', $this->tempRemoteDir, $cloneBDir], $this->tempRootDir);
        $this->runGit(['config', 'user.name', 'Clone Sectioned'], $cloneBDir);
        $this->runGit(['config', 'user.email', 'clone-sectioned@example.com'], $cloneBDir);
        $storageB = new GitNotesStorage($cloneBDir);
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 90))),
            $commit1Sha,
        );
        $storageB->pushNotes();

        self::assertTrue($storage->fetchNotes());
        $fetched = (new GitNotesStorage($this->tempRepoDir))->readNote($commit1Sha);
        self::assertNotNull($fetched?->coverage);
        self::assertSame(90.0, $fetched->coverage->project->percentage);

        // Record without fetch onto a commit with a legacy note overwrites it with sectioned v1 JSON
        file_put_contents($this->tempRepoDir . '/app.txt', "second\n");
        $this->runGit(['add', 'app.txt']);
        $this->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commit2Sha]);

        $recordTester = new CommandTester(new RecordCommand(storage: $storage));
        $recordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $recordExit);
        $recorded = (new GitNotesStorage($this->tempRepoDir))->readNote($commit2Sha);
        self::assertNotNull($recorded?->coverage);
        self::assertSame(85.0, $recorded->coverage->project->percentage);
    }

    public function testRecordCompareAndQualityGatesWithSourceAnalysisAndCrap(): void
    {
        mkdir($this->tempRepoDir . '/src', 0777, true);
        file_put_contents($this->tempRepoDir . '/src/Worker.php', <<<'PHP'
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
        $this->runGit(['add', 'src/Worker.php']);
        $this->runGit(['commit', '-m', 'Baseline Worker']);
        $this->runGit(['push', '-u', 'origin', 'main']);

        $cloverBase = $this->tempRepoDir . '/clover-base.xml';
        file_put_contents($cloverBase, $this->buildCloverXmlWithCrap(100, 80, 12.0));

        $storage = new GitNotesStorage($this->tempRepoDir);
        $recordTester = new CommandTester(new RecordCommand(storage: $storage));
        $baseRecordExit = $recordTester->execute([
            '--clover' => $cloverBase,
            '--source' => ['src'],
            '--workspace' => $this->tempRepoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $baseRecordExit);
        self::assertStringContainsString('cognitive max 0', $recordTester->getDisplay());

        // Feature branch degrades complexity, type coverage, and CRAP
        $this->runGit(['checkout', '-b', 'feature/regress']);
        file_put_contents($this->tempRepoDir . '/src/Worker.php', <<<'PHP'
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
        $this->runGit(['add', 'src/Worker.php']);
        $this->runGit(['commit', '-m', 'Regress Worker']);

        $cloverCurr = $this->tempRepoDir . '/clover-curr.xml';
        file_put_contents($cloverCurr, $this->buildCloverXmlWithCrap(100, 82, 42.0));

        $compareTester = new CommandTester(new CompareCommand(storage: $storage));
        $mdExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--format' => 'markdown',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mdExit);
        $md = $compareTester->getDisplay();
        self::assertStringContainsString('### 📊 Quality Summary', $md);
        self::assertStringContainsString('| Max CRAP | 12.00 | 42.00 (1 > 30) | 🔴 **+30.00** |', $md);
        self::assertStringContainsString('| Cognitive Complexity |', $md);
        self::assertStringContainsString('| Type Coverage | 100.00% | 0.00% (0/2) | 🔴 **-100.00%** |', $md);

        // Source-only compare works without --clover
        $sourceOnlyCompareExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--format' => 'console',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyCompareExit);
        self::assertStringContainsString('Cognitive Complexity:', $compareTester->getDisplay());
        self::assertStringNotContainsString('Overall Coverage:', $compareTester->getDisplay());

        // Mismatched quality gates without their corresponding collector fail cleanly
        $covGateWithoutCloverExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--max-drop' => '0',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $covGateWithoutCloverExit);
        self::assertStringContainsString('require --clover', $compareTester->getDisplay());

        $astGateWithoutSourceExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--base' => 'origin/main',
            '--workspace' => $this->tempRepoDir,
            '--max-cognitive-complexity' => '5',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $astGateWithoutSourceExit);
        self::assertStringContainsString('require --source', $compareTester->getDisplay());

        // Source-only record works without --clover
        $sourceOnlyExit = $recordTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->tempRepoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyExit);
        $featNote = (new GitNotesStorage($this->tempRepoDir))->readNote('HEAD');
        self::assertNotNull($featNote);
        self::assertNull($featNote->coverage);
        self::assertNotNull($featNote->complexity);
        self::assertNotNull($featNote->types);

        // Check all new quality gates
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
                '--workspace' => $this->tempRepoDir,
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

    private function buildCloverXmlWithCrap(int $statements, int $covered, float $crap): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->tempRepoDir}/src/Worker.php">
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
