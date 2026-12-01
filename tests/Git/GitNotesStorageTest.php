<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;

final class GitNotesStorageTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-storage', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testFetchNotesIgnoresMissingRemoteRefAndThrowsOnUnreachableRemote(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "init\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Init']);

        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);

        // Missing refs/notes/quality on a reachable origin returns cleanly without throwing
        $storage->fetchNotes();
        self::assertNull($storage->readNote('HEAD'));
        self::assertNull($storage->resolveBaseline('nonexistent-branch', BaselineResolutionStrategy::Direct));

        // Unreachable remote throws RuntimeException
        try {
            $storage->fetchNotes(remote: 'nonexistent-remote');
            self::fail('Expected fetchNotes() to throw RuntimeException for unreachable remote.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $storage->pushNotes(remote: 'nonexistent-remote');
    }

    public function testConcurrentNotePushesMergeSectionsAcrossClones(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        file_put_contents($this->git->repoDir . '/app.txt', "v2\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // Clone B shares the same remote and commits/notes state
        $cloneBDir = $this->git->createClone('clone-b', 'Clone B', 'clone-b@example.com');

        $storageA = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        $storageB = new GitNotesStorage(QualitySerializer::createDefault(), $cloneBDir);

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
        $storageA->fetchNotes();
        $note1 = $storageA->readNote($commit1Sha);
        $note2 = $storageA->readNote($commit2Sha);
        self::assertNotNull($note1?->coverage);
        self::assertNotNull($note2?->coverage);
        self::assertSame(85.0, $note1->coverage->project->percentage);
        self::assertSame(90.0, $note2->coverage->project->percentage);
    }

    public function testResolveBaselineWithRequiredSectionSkipsNonCoverageNotes(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "c1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1 with coverage']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        $storage->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );

        // Merge-base commit has a valid note without a coverage section
        file_put_contents($this->git->repoDir . '/app.txt', "c2\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 2 non-coverage note']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":2.0}}', $commit2Sha]);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feature/test']);
        file_put_contents($this->git->repoDir . '/app.txt', "feature\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Feature commit']);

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
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        $storage->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            $commit1Sha,
        );
        $storage->pushNotes();

        // Replace local note with malformed content
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', 'not-valid-json', $commit1Sha]);
        self::assertNull($storage->readNote($commit1Sha));

        $storage->fetchNotes();
        $recovered = (new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir))->readNote($commit1Sha);
        self::assertNotNull($recovered?->coverage);
        self::assertSame(80.0, $recovered->coverage->project->percentage);
    }

    public function testPushNotesRetriesOnRaceAndAbortsOnNonRaceRejection(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        file_put_contents($this->git->repoDir . '/app.txt', "v2\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // Clone A creates a non-coverage note on Commit 1 and stages it in a temporary ref on origin
        $cloneADir = $this->git->createClone('clone-a', 'Clone A', 'clone-a@example.com');
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":2.0}}', $commit1Sha], $cloneADir);
        $this->git->runGit(['push', 'origin', 'refs/notes/quality:refs/tmp/clone-a-notes'], $cloneADir);

        // One-shot pre-receive hook simulates Clone A winning the push race between Clone B's fetch and push
        $raceMarker = $this->git->rootDir . '/race-once.marker';
        file_put_contents($raceMarker, '1');
        $hookPath = $this->git->remoteDir . '/hooks/pre-receive';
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

        $storageB = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 88))),
            $commit1Sha,
        );
        $storageB->pushNotes();

        // Attempt 1 tripped the hook and deleted the marker; attempt 2 merged both sections and succeeded
        self::assertFileDoesNotExist($raceMarker);

        $storageA = new GitNotesStorage(QualitySerializer::createDefault(), $cloneADir);
        $storageA->fetchNotes();
        $rawMerged = $this->git->runGit(['notes', '--ref=quality', 'show', $commit1Sha], $cloneADir);
        $decodedMerged = json_decode($rawMerged, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedMerged);
        self::assertArrayHasKey('coverage', $decodedMerged);
        self::assertArrayHasKey('duplication', $decodedMerged);

        // Non-race rejection (e.g. protected ref) must fail immediately after 1 attempt without retrying
        $counterFile = $this->git->rootDir . '/reject-count.txt';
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
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);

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

    public function testFetchNotesHandlesFutureVersionConflictsSafely(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "v1\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1 v1 coverage']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        file_put_contents($this->git->repoDir . '/app.txt', "v2\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 2']);
        $commit2Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // Clone B pushes a v2 note on Commit 2
        $cloneBDir = $this->git->createClone('clone-v2', 'Clone V2', 'clone-v2@example.com');
        $v2RemoteJson = '{"version":2,"coverage":{"project":{"statements":100,"covered":95,"percentage":95.0}},"complexity":{"max":4}}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2RemoteJson, $commit2Sha], $cloneBDir);
        $this->git->runGit(['push', 'origin', 'refs/notes/quality'], $cloneBDir);

        // Local repo has a conflicting v1 note on Commit 2 (v1/v2 conflict): fetchNotes() must succeed and preserve remote v2
        $storageA = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        $storageA->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 70))),
            $commit2Sha,
        );
        $storageA->fetchNotes();
        self::assertEquals(
            json_decode($v2RemoteJson, true, 512, JSON_THROW_ON_ERROR),
            json_decode($this->git->runGit(['notes', '--ref=quality', 'show', $commit2Sha]), true, 512, JSON_THROW_ON_ERROR),
        );

        // v2/v2 conflict (different v2 blobs locally and on remote) also syncs cleanly without throwing
        $v2LocalJson = '{"version":2,"complexity":{"max":8}}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2LocalJson, $commit2Sha]);
        $storageA->fetchNotes();
        self::assertSame($v2LocalJson, $this->git->runGit(['notes', '--ref=quality', 'show', $commit2Sha]));
        self::assertNull($storageA->resolveBaseline($commit1Sha, BaselineResolutionStrategy::Direct));
    }

    public function testLegacyFlatNotesAreIgnoredOnReadAndAdoptedFromRemoteOnFetch(): void
    {
        file_put_contents($this->git->repoDir . '/app.txt', "init\n");
        $this->git->runGit(['add', 'app.txt']);
        $this->git->runGit(['commit', '-m', 'Commit 1']);
        $commit1Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $legacyJson = '{"project":{"statements":100,"covered":80,"percentage":80.0},"items":{},"version":1}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commit1Sha]);

        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir);
        self::assertNull($storage->readNote($commit1Sha));

        // Remote has valid sectioned note on Commit 1 while local still has legacy note: fetchNotes() adopts remote
        $cloneBDir = $this->git->createClone('clone-sectioned', 'Clone Sectioned', 'clone-sectioned@example.com');
        $storageB = new GitNotesStorage(QualitySerializer::createDefault(), $cloneBDir);
        $storageB->recordNote(
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 90))),
            $commit1Sha,
        );
        $storageB->pushNotes();

        $storage->fetchNotes();
        $fetched = (new GitNotesStorage(QualitySerializer::createDefault(), $this->git->repoDir))->readNote($commit1Sha);
        self::assertNotNull($fetched?->coverage);
        self::assertSame(90.0, $fetched->coverage->project->percentage);
    }
}
