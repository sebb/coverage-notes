<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

final class BackfillCommandTest extends TestCase
{
    private GitRepository $git;
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-backfill', withRemote: true);
        $this->originalPath = getenv('PATH') ?: '';

        $binDir = $this->git->rootDir . '/bin';
        mkdir($binDir, 0777, true);
        file_put_contents(
            $binDir . '/composer',
            <<<'PHP'
            #!/usr/bin/env php
            <?php
            $config = json_decode((string) file_get_contents('composer.json'), true);
            $target = is_array($config) && is_string($config['autoload']['files'][0] ?? null)
                ? $config['autoload']['files'][0]
                : 'src/Calculator.php';
            if (!is_dir('vendor')) {
                mkdir('vendor', 0777, true);
            }
            file_put_contents('vendor/autoload.php', "<?php\n\nrequire_once __DIR__ . '/../{$target}';\n");
            PHP,
        );
        chmod($binDir . '/composer', 0755);
        putenv('PATH=' . $binDir . PATH_SEPARATOR . $this->originalPath);

        // Create an untracked vendor directory and a nested subdirectory to test getRepositoryRoot()
        mkdir($this->git->repoDir . '/vendor', 0777, true);
        mkdir($this->git->repoDir . '/src/Sub', 0777, true);
        file_put_contents(
            $this->git->repoDir . '/vendor/autoload.php',
            "<?php\n\nrequire_once __DIR__ . '/../src/Calculator.php';\n",
        );
        file_put_contents($this->git->repoDir . '/.gitignore', "/vendor/\n");
        $this->git->runGit(['add', '.gitignore']);
        $this->git->runGit(['commit', '-m', 'Add gitignore']);
    }

    protected function tearDown(): void
    {
        if ($this->originalPath !== null) {
            putenv('PATH=' . $this->originalPath);
        }

        $this->git->cleanup();
    }

    public function testBackfillsFromSubdirectoryTracksClassChangesAndHandlesErrors(): void
    {
        $subDir = $this->git->repoDir . '/src/Sub';
        $subDirStorage = TestContainerFactory::createStorage($subDir);
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // Commit 1: fails the test command without generating coverage.xml
        file_put_contents($this->git->repoDir . '/state.txt', 'fail');
        $this->git->runGit(['add', 'state.txt']);
        $this->git->runGit(['commit', '-m', 'Failing commit']);
        $failingSha = $this->git->runGit(['rev-parse', 'HEAD']);

        // Commit 2: has composer.json without composer.lock and generates invalid XML
        file_put_contents($this->git->repoDir . '/state.txt', 'invalid-xml');
        file_put_contents($this->git->repoDir . '/composer.json', '{"autoload":{"files":["src/Calculator.php"]}}');
        $this->git->runGit(['add', 'state.txt', 'composer.json']);
        $this->git->runGit(['commit', '-m', 'Invalid XML commit']);
        $invalidXmlSha = $this->git->runGit(['rev-parse', 'HEAD']);

        // Commit 3: missing note, Calculator lives at legacy-src/Calculator.php (50% coverage: 10/20 statements)
        file_put_contents($this->git->repoDir . '/state.txt', 'run');
        mkdir($this->git->repoDir . '/legacy-src', 0777, true);
        file_put_contents($this->git->repoDir . '/legacy-src/Calculator.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Service;

        final class Calculator
        {
            public static function covered(): int
            {
                return 10;
            }
        }
        PHP);
        file_put_contents($this->git->repoDir . '/composer.json', '{"autoload":{"files":["legacy-src/Calculator.php"]}}');
        file_put_contents($this->git->repoDir . '/composer.lock', '{"content-hash":"commit-3"}');
        $this->git->runGit(['add', 'state.txt', 'composer.json', 'composer.lock', 'legacy-src/Calculator.php']);
        $this->git->runGit(['commit', '-m', 'Calculator at 50 percent']);
        $calc50Sha = $this->git->runGit(['rev-parse', 'HEAD']);

        // Commit 4: moves Calculator to src/Calculator.php (100% coverage: 20/20) with a pre-existing 90% note
        $this->git->runGit(['rm', 'legacy-src/Calculator.php']);
        file_put_contents($this->git->repoDir . '/src/Calculator.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Service;

        final class Calculator
        {
            public static function covered(): int
            {
                return 20;
            }
        }
        PHP);
        file_put_contents($this->git->repoDir . '/composer.json', '{"autoload":{"files":["src/Calculator.php"]}}');
        file_put_contents($this->git->repoDir . '/composer.lock', '{"content-hash":"commit-4"}');
        $this->git->runGit(['add', 'composer.json', 'composer.lock', 'src/Calculator.php']);
        $this->git->runGit(['commit', '-m', 'Calculator at 100 percent']);
        $calc100Sha = $this->git->runGit(['rev-parse', 'HEAD']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 18))), $calc100Sha);

        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $cmd = <<<'SH'
        STATE=$(cat state.txt)
        if [ "$STATE" = "fail" ]; then exit 1; fi
        if [ ! -d vendor ] || [ -L vendor ]; then exit 1; fi
        if [ "$STATE" = "invalid-xml" ]; then
          echo "not-xml" > coverage.xml
          exit 0
        fi
        COVERED=$(php -r 'require "vendor/autoload.php"; echo \App\Service\Calculator::covered();')
        cat <<XML > coverage.xml
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage>
          <project>
            <file name="$(pwd)/src/Calculator.php">
              <class name="App\\Service\\Calculator"><metrics statements="20" coveredstatements="$COVERED"/></class>
              <metrics statements="20" coveredstatements="$COVERED"/>
            </file>
            <metrics statements="20" coveredstatements="$COVERED"/>
          </project>
        </coverage>
        XML
        SH;

        // Run from subdirectory to confirm repository root resolution locates <repo-root>/vendor
        $tester = TestContainerFactory::createCommandTester('backfill', $subDirStorage);
        $exitCode = $tester->execute([
            '--limit' => '4',
            '--branch' => 'main',
            '--command' => $cmd,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Skipping', $display);
        self::assertStringContainsString('Failing commit', $display);
        self::assertStringContainsString('Invalid XML commit', $display);
        self::assertStringContainsString('Calculator at 50 percent', $display);
        self::assertStringContainsString('50.00%', $display);

        self::assertNull($storage->readNote($failingSha));
        self::assertNull($storage->readNote($invalidXmlSha));

        $calc50Note = $storage->readNote($calc50Sha);
        self::assertNotNull($calc50Note?->coverage);
        self::assertSame(50.0, $calc50Note->coverage->project->percentage);
        self::assertSame(50.0, $calc50Note->coverage->items['App\Service\Calculator']->percentage);

        // Pre-existing note was preserved (90.0%) when --force is not passed
        $calc100Note = $storage->readNote($calc100Sha);
        self::assertNotNull($calc100Note?->coverage);
        self::assertSame(90.0, $calc100Note->coverage->project->percentage);

        // Running again with --push on the latest 2 commits reports that all already have notes and pushes existing notes
        $noopExit = $tester->execute([
            '--limit' => '2',
            '--branch' => 'main',
            '--command' => $cmd,
            '--no-fetch' => true,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $noopExit);
        self::assertStringContainsString('All inspected commits already have quality notes.', $tester->getDisplay());
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $tester->getDisplay());

        // Verify pushed notes exist in remote by deleting local ref and fetching from origin
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality']);
        $freshStorage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertNull($freshStorage->readNote($calc50Sha));
        $freshStorage->fetchNotes();
        $fetchedNote = TestContainerFactory::createStorage($this->git->repoDir)->readNote($calc50Sha);
        self::assertNotNull($fetchedNote?->coverage);
        self::assertSame(50.0, $fetchedNote->coverage->project->percentage);

        // Corrupted/non-JSON note is treated as missing by readNote() and overwritten by backfill
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', 'corrupted-json', $calc50Sha]);
        self::assertNull(TestContainerFactory::createStorage($this->git->repoDir)->readNote($calc50Sha));
        $repairExit = $tester->execute([
            '--limit' => '2',
            '--branch' => 'main',
            '--command' => $cmd,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $repairExit);
        $repairedNote = TestContainerFactory::createStorage($this->git->repoDir)->readNote($calc50Sha);
        self::assertNotNull($repairedNote?->coverage);
        self::assertSame(50.0, $repairedNote->coverage->project->percentage);

        // Running with --force recomputes Calculator at 100% (18/20 -> 20/20) without reading existing notes
        $forceExit = $tester->execute([
            '--limit' => '1',
            '--branch' => 'main',
            '--command' => $cmd,
            '--force' => true,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $forceExit);
        $recomputedNote = TestContainerFactory::createStorage($this->git->repoDir)->readNote($calc100Sha);
        self::assertNotNull($recomputedNote?->coverage);
        self::assertSame(100.0, $recomputedNote->coverage->project->percentage);
        self::assertSame(100.0, $recomputedNote->coverage->items['App\Service\Calculator']->percentage);

        // Verify push failure returns Command::FAILURE
        $pushFailExit = $tester->execute([
            '--limit' => '1',
            '--branch' => 'main',
            '--command' => $cmd,
            '--force' => true,
            '--no-fetch' => true,
            '--push' => true,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $pushFailExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $tester->getDisplay());
    }

    public function testAbortsWhenFetchFailsAndHandlesInvalidBranchAndWorktreeErrors(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $tester = TestContainerFactory::createCommandTester('backfill', $storage);

        // Fetch failure against nonexistent remote aborts before inspecting history
        $fetchFailExit = $tester->execute([
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $fetchFailExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $tester->getDisplay());

        // Invalid branch fails cleanly
        $invalidBranchExit = $tester->execute([
            '--branch' => 'non-existent-branch',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $invalidBranchExit);
        self::assertStringContainsString('Failed to read git log', $tester->getDisplay());

        // Non-git directory falls back cleanly in getRepositoryRoot() and removeWorktree() cleans up orphan directories
        $nonGitDir = $this->git->rootDir . '/non-git';
        mkdir($nonGitDir, 0777, true);
        self::assertSame($nonGitDir, TestContainerFactory::createStorage($nonGitDir)->getRepositoryRoot());
        $storage->removeWorktree($nonGitDir);
        self::assertDirectoryDoesNotExist($nonGitDir);

        // Full refs/notes/... prefix is handled cleanly by normalizeNotesRef(), and missing notes resolve to null
        $storage->fetchNotes('refs/notes/quality');
        self::assertNull($storage->resolveBaseline('HEAD', BaselineResolutionStrategy::MergeBase));

        // Adding a worktree for an invalid ref throws RuntimeException
        $this->expectException(RuntimeException::class);
        $storage->addWorktree($this->git->rootDir . '/bad-worktree', 'nonexistent-commit');
    }

    public function testBackfillsCommitRangeWithoutDefaultLimitAndHandlesEmptyRangeAndConflicts(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        file_put_contents($this->git->repoDir . '/range-file.txt', "base\n");
        $this->git->runGit(['add', 'range-file.txt']);
        $this->git->runGit(['commit', '-m', 'Base before range']);
        $baseSha = $this->git->runGit(['rev-parse', 'HEAD']);
        $this->git->runGit(['tag', 'v0.1.0']);

        // 11th commit back from HEAD (beyond default 10-commit limit) without a coverage note
        file_put_contents($this->git->repoDir . '/range-file.txt', "commit-01\n");
        $this->git->runGit(['add', 'range-file.txt']);
        $this->git->runGit(['commit', '-m', 'Range commit 01 missing note']);
        $missingSha = $this->git->runGit(['rev-parse', 'HEAD']);

        $annotatedShas = [];
        for ($i = 2; $i <= 11; ++$i) {
            file_put_contents($this->git->repoDir . '/range-file.txt', sprintf("commit-%02d\n", $i));
            $this->git->runGit(['add', 'range-file.txt']);
            $this->git->runGit(['commit', '-m', sprintf('Range commit %02d', $i)]);
            $sha = $this->git->runGit(['rev-parse', 'HEAD']);
            $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 18))), $sha);
            $annotatedShas[$i] = $sha;
        }

        $fastCmd = <<<'SH'
        cat <<XML > custom-clover.xml
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage>
          <project>
            <file name="$(pwd)/src/Calculator.php">
              <class name="App\\Service\\Calculator"><metrics statements="20" coveredstatements="20"/></class>
              <metrics statements="20" coveredstatements="20"/>
            </file>
            <metrics statements="20" coveredstatements="20"/>
          </project>
        </coverage>
        XML
        SH;

        $tester = TestContainerFactory::createCommandTester('backfill', $storage);

        $rangeExit = $tester->execute([
            'range' => 'v0.1.0..HEAD',
            '--command' => $fastCmd,
            '--clover' => 'custom-clover.xml',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $rangeExit);
        self::assertNull($storage->readNote($baseSha));

        $backfilledNote = $storage->readNote($missingSha);
        self::assertNotNull($backfilledNote?->coverage);
        self::assertSame(100.0, $backfilledNote->coverage->project->percentage);

        $preservedNote = $storage->readNote($annotatedShas[11]);
        self::assertNotNull($preservedNote?->coverage);
        self::assertSame(90.0, $preservedNote->coverage->project->percentage);

        // Explicit --limit with --force only overwrites the newest commit in the range
        $limitedForceExit = $tester->execute([
            'range' => 'v0.1.0..HEAD',
            '--limit' => '1',
            '--force' => true,
            '--command' => $fastCmd,
            '--clover' => 'custom-clover.xml',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $limitedForceExit);

        $overwrittenNote = $storage->readNote($annotatedShas[11]);
        self::assertNotNull($overwrittenNote?->coverage);
        self::assertSame(100.0, $overwrittenNote->coverage->project->percentage);

        $untouchedNote = $storage->readNote($annotatedShas[10]);
        self::assertNotNull($untouchedNote?->coverage);
        self::assertSame(90.0, $untouchedNote->coverage->project->percentage);

        // Empty commit range exits cleanly without attempting to push
        $emptyExit = $tester->execute([
            'range' => 'HEAD..HEAD',
            '--no-fetch' => true,
            '--push' => true,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::SUCCESS, $emptyExit);
        self::assertStringContainsString('No commits found.', $tester->getDisplay());

        // Passing both range and --branch fails clearly
        $conflictExit = $tester->execute([
            'range' => 'v0.1.0..HEAD',
            '--branch' => 'main',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $conflictExit);
        self::assertStringContainsString('Cannot specify both a commit range argument and the --branch option.', $tester->getDisplay());
    }

    public function testFastAstOnlyBackfillPopulatesComplexityAndTypesWithoutRunningTests(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // Remove vendor/ to confirm AST-only backfill does not require PHPUnit or Composer dependencies
        (new Process(['rm', '-rf', $this->git->repoDir . '/vendor']))->mustRun();

        file_put_contents($this->git->repoDir . '/src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function greet(string $name): string
            {
                return $name !== '' ? $name : 'world';
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Sample.php']);
        $this->git->runGit(['commit', '-m', 'Add Sample with coverage only']);
        $sha1 = $this->git->runGit(['rev-parse', 'HEAD']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 16))), $sha1);

        file_put_contents($this->git->repoDir . '/src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function greet($name)
            {
                if ($name !== '') {
                    foreach ([$name] as $item) {
                        if ($item !== 'x') {
                            return $item;
                        }
                    }
                }

                return 'world';
            }
        }
        PHP);
        $this->git->runGit(['add', 'src/Sample.php']);
        $this->git->runGit(['commit', '-m', 'Update Sample without any note']);
        $sha2 = $this->git->runGit(['rev-parse', 'HEAD']);

        $tester = TestContainerFactory::createCommandTester('backfill', $storage);
        // Inspecting 3 commits includes initial commit without src/ directory (skips cleanly)
        $exitCode = $tester->execute([
            '--source' => ['src'],
            '--limit' => '3',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('none of the specified source paths exist at this commit', $tester->getDisplay());

        // Commit 1 kept its existing 80% coverage AND gained complexity + types sections
        $note1 = $storage->readNote($sha1);
        self::assertNotNull($note1);
        self::assertNotNull($note1->coverage);
        self::assertSame(80.0, $note1->coverage->project->percentage);
        self::assertNotNull($note1->complexity);
        self::assertSame(1, $note1->complexity->project->cognitive->max);
        self::assertNotNull($note1->types);
        self::assertSame(100.0, $note1->types->project->percentage);

        // Commit 2 gained complexity + types without needing coverage
        $note2 = $storage->readNote($sha2);
        self::assertNotNull($note2);
        self::assertNull($note2->coverage);
        self::assertNotNull($note2->complexity);
        self::assertSame(6, $note2->complexity->project->cognitive->max);
        self::assertNotNull($note2->types);
        self::assertSame(0.0, $note2->types->project->percentage);

        // Now backfill coverage onto Commit 2 (which has AST-only note) without --force
        $covCmd = <<<'SH'
        cat <<XML > coverage.xml
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage><project><metrics statements="10" coveredstatements="9"/></project></coverage>
        XML
        SH;
        $covExit = $tester->execute([
            '--command' => $covCmd,
            '--limit' => '1',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $covExit);
        $mergedNote2 = $storage->readNote($sha2);
        self::assertNotNull($mergedNote2?->coverage);
        self::assertSame(90.0, $mergedNote2->coverage->project->percentage);
        self::assertNotNull($mergedNote2->complexity);

        // Absolute --source path inside repo root is normalized cleanly with --force
        $absExit = $tester->execute([
            '--source' => [$this->git->repoDir . '/src'],
            '--limit' => '1',
            '--force' => true,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $absExit);
        self::assertStringContainsString('Recorded quality note on', $tester->getDisplay());

        // Absolute --source path outside repo root fails cleanly
        $outsideAbsExit = $tester->execute([
            '--source' => ['/outside/repo/src'],
            '--limit' => '1',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $outsideAbsExit);
        self::assertStringContainsString('must be inside the repository root', $tester->getDisplay());

        // Path traversal escaping repo root fails cleanly
        $traversalExit = $tester->execute([
            '--source' => ['../escape/src'],
            '--limit' => '1',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $traversalExit);
        self::assertStringContainsString('cannot traverse outside the repository root', $tester->getDisplay());
    }

    public function testBackfillUsesProjectConfigSourceAndRef(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Sample.php', "<?php\nfinal class Sample { public function f(mixed \$x): int { return 1; } }\n");
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'source' => ['src'],
            'ref' => 'config-ref',
        ], JSON_THROW_ON_ERROR));
        $this->git->runGit(['add', 'src/Sample.php', 'quality-notes.json']);
        $this->git->runGit(['commit', '-m', 'Add Sample and config']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $tester = TestContainerFactory::createCommandTester('backfill', $storage);
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--limit' => '1',
            '--no-fetch' => true,
        ]));

        self::assertStringContainsString('(1 mixed)', $tester->getDisplay());
        $note = $storage->readNote('HEAD', 'config-ref');
        self::assertNotNull($note?->complexity);
        self::assertNotNull($note->types);
    }
}
