<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Command\BackfillCommand;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class BackfillCommandTest extends TestCase
{
    private string $tempRootDir;
    private string $tempRemoteDir;
    private string $tempRepoDir;
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->tempRootDir = sys_get_temp_dir() . '/quality-notes-backfill-' . bin2hex(random_bytes(6));
        $this->tempRemoteDir = $this->tempRootDir . '/remote.git';
        $this->tempRepoDir = $this->tempRootDir . '/repo';
        $this->originalPath = getenv('PATH') ?: '';

        mkdir($this->tempRemoteDir, 0777, true);
        mkdir($this->tempRepoDir, 0777, true);

        $binDir = $this->tempRootDir . '/bin';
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

        $this->runGit(['init', '--bare'], $this->tempRemoteDir);
        $this->runGit(['init', '-b', 'main']);
        $this->runGit(['config', 'user.name', 'Test User']);
        $this->runGit(['config', 'user.email', 'test@example.com']);
        $this->runGit(['remote', 'add', 'origin', $this->tempRemoteDir]);

        // Create an untracked vendor directory and a nested subdirectory to test getRepositoryRoot()
        mkdir($this->tempRepoDir . '/vendor', 0777, true);
        mkdir($this->tempRepoDir . '/src/Sub', 0777, true);
        file_put_contents(
            $this->tempRepoDir . '/vendor/autoload.php',
            "<?php\n\nrequire_once __DIR__ . '/../src/Calculator.php';\n",
        );
        file_put_contents($this->tempRepoDir . '/.gitignore', "/vendor/\n");
        $this->runGit(['add', '.gitignore']);
        $this->runGit(['commit', '-m', 'Add gitignore']);
    }

    protected function tearDown(): void
    {
        if ($this->originalPath !== null) {
            putenv('PATH=' . $this->originalPath);
        }

        if (is_dir($this->tempRootDir)) {
            (new Process(['rm', '-rf', $this->tempRootDir]))->run();
        }
    }

    public function testBackfillsFromSubdirectoryTracksClassChangesAndHandlesErrors(): void
    {
        $subDir = $this->tempRepoDir . '/src/Sub';
        $subDirStorage = new GitNotesStorage($subDir);
        $storage = new GitNotesStorage($this->tempRepoDir);

        // Commit 1: fails the test command without generating coverage.xml
        file_put_contents($this->tempRepoDir . '/state.txt', 'fail');
        $this->runGit(['add', 'state.txt']);
        $this->runGit(['commit', '-m', 'Failing commit']);
        $failingSha = $this->runGit(['rev-parse', 'HEAD']);

        // Commit 2: has composer.json without composer.lock and generates invalid XML
        file_put_contents($this->tempRepoDir . '/state.txt', 'invalid-xml');
        file_put_contents($this->tempRepoDir . '/composer.json', '{"autoload":{"files":["src/Calculator.php"]}}');
        $this->runGit(['add', 'state.txt', 'composer.json']);
        $this->runGit(['commit', '-m', 'Invalid XML commit']);
        $invalidXmlSha = $this->runGit(['rev-parse', 'HEAD']);

        // Commit 3: missing note, Calculator lives at legacy-src/Calculator.php (50% coverage: 10/20 statements)
        file_put_contents($this->tempRepoDir . '/state.txt', 'run');
        mkdir($this->tempRepoDir . '/legacy-src', 0777, true);
        file_put_contents($this->tempRepoDir . '/legacy-src/Calculator.php', <<<'PHP'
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
        file_put_contents($this->tempRepoDir . '/composer.json', '{"autoload":{"files":["legacy-src/Calculator.php"]}}');
        file_put_contents($this->tempRepoDir . '/composer.lock', '{"content-hash":"commit-3"}');
        $this->runGit(['add', 'state.txt', 'composer.json', 'composer.lock', 'legacy-src/Calculator.php']);
        $this->runGit(['commit', '-m', 'Calculator at 50 percent']);
        $calc50Sha = $this->runGit(['rev-parse', 'HEAD']);

        // Commit 4: moves Calculator to src/Calculator.php (100% coverage: 20/20) with a pre-existing 90% note
        $this->runGit(['rm', 'legacy-src/Calculator.php']);
        file_put_contents($this->tempRepoDir . '/src/Calculator.php', <<<'PHP'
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
        file_put_contents($this->tempRepoDir . '/composer.json', '{"autoload":{"files":["src/Calculator.php"]}}');
        file_put_contents($this->tempRepoDir . '/composer.lock', '{"content-hash":"commit-4"}');
        $this->runGit(['add', 'composer.json', 'composer.lock', 'src/Calculator.php']);
        $this->runGit(['commit', '-m', 'Calculator at 100 percent']);
        $calc100Sha = $this->runGit(['rev-parse', 'HEAD']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 18))), $calc100Sha);

        $this->runGit(['push', '-u', 'origin', 'main']);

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
        $tester = new CommandTester(new BackfillCommand(storage: $subDirStorage));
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
        $this->runGit(['update-ref', '-d', 'refs/notes/quality']);
        $freshStorage = new GitNotesStorage($this->tempRepoDir);
        self::assertNull($freshStorage->readNote($calc50Sha));
        self::assertTrue($freshStorage->fetchNotes());
        $fetchedNote = (new GitNotesStorage($this->tempRepoDir))->readNote($calc50Sha);
        self::assertNotNull($fetchedNote?->coverage);
        self::assertSame(50.0, $fetchedNote->coverage->project->percentage);

        // Corrupted/non-JSON note is treated as missing by readNote() and overwritten by backfill
        $this->runGit(['notes', '--ref=quality', 'add', '-f', '-m', 'corrupted-json', $calc50Sha]);
        self::assertNull((new GitNotesStorage($this->tempRepoDir))->readNote($calc50Sha));
        $repairExit = $tester->execute([
            '--limit' => '2',
            '--branch' => 'main',
            '--command' => $cmd,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $repairExit);
        $repairedNote = (new GitNotesStorage($this->tempRepoDir))->readNote($calc50Sha);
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
        $recomputedNote = (new GitNotesStorage($this->tempRepoDir))->readNote($calc100Sha);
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
        self::assertStringContainsString('Failed to push git notes ref', $tester->getDisplay());
    }

    public function testAbortsWhenFetchFailsAndHandlesInvalidBranchAndWorktreeErrors(): void
    {
        $storage = new GitNotesStorage($this->tempRepoDir);
        $tester = new CommandTester(new BackfillCommand(storage: $storage));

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
        $nonGitDir = $this->tempRootDir . '/non-git';
        mkdir($nonGitDir, 0777, true);
        self::assertSame($nonGitDir, (new GitNotesStorage($nonGitDir))->getRepositoryRoot());
        $storage->removeWorktree($nonGitDir);
        self::assertDirectoryDoesNotExist($nonGitDir);

        // Full refs/notes/... prefix is handled cleanly by normalizeNotesRef(), and missing notes resolve to null
        self::assertTrue($storage->fetchNotes('refs/notes/quality'));
        self::assertNull($storage->resolveBaseline('HEAD', BaselineResolutionStrategy::MergeBase));

        // Adding a worktree for an invalid ref throws RuntimeException
        $this->expectException(RuntimeException::class);
        $storage->addWorktree($this->tempRootDir . '/bad-worktree', 'nonexistent-commit');
    }

    public function testBackfillsCommitRangeWithoutDefaultLimitAndHandlesEmptyRangeAndConflicts(): void
    {
        $storage = new GitNotesStorage($this->tempRepoDir);

        file_put_contents($this->tempRepoDir . '/range-file.txt', "base\n");
        $this->runGit(['add', 'range-file.txt']);
        $this->runGit(['commit', '-m', 'Base before range']);
        $baseSha = $this->runGit(['rev-parse', 'HEAD']);
        $this->runGit(['tag', 'v0.1.0']);

        // 11th commit back from HEAD (beyond default 10-commit limit) without a coverage note
        file_put_contents($this->tempRepoDir . '/range-file.txt', "commit-01\n");
        $this->runGit(['add', 'range-file.txt']);
        $this->runGit(['commit', '-m', 'Range commit 01 missing note']);
        $missingSha = $this->runGit(['rev-parse', 'HEAD']);

        $annotatedShas = [];
        for ($i = 2; $i <= 11; ++$i) {
            file_put_contents($this->tempRepoDir . '/range-file.txt', sprintf("commit-%02d\n", $i));
            $this->runGit(['add', 'range-file.txt']);
            $this->runGit(['commit', '-m', sprintf('Range commit %02d', $i)]);
            $sha = $this->runGit(['rev-parse', 'HEAD']);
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

        $tester = new CommandTester(new BackfillCommand(storage: $storage));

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
        $storage = new GitNotesStorage($this->tempRepoDir);

        // Remove vendor/ to confirm AST-only backfill does not require PHPUnit or Composer dependencies
        (new Process(['rm', '-rf', $this->tempRepoDir . '/vendor']))->mustRun();

        file_put_contents($this->tempRepoDir . '/src/Sample.php', <<<'PHP'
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
        $this->runGit(['add', 'src/Sample.php']);
        $this->runGit(['commit', '-m', 'Add Sample with coverage only']);
        $sha1 = $this->runGit(['rev-parse', 'HEAD']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 16))), $sha1);

        file_put_contents($this->tempRepoDir . '/src/Sample.php', <<<'PHP'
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
        $this->runGit(['add', 'src/Sample.php']);
        $this->runGit(['commit', '-m', 'Update Sample without any note']);
        $sha2 = $this->runGit(['rev-parse', 'HEAD']);

        $tester = new CommandTester(new BackfillCommand(storage: $storage));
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
            '--source' => [$this->tempRepoDir . '/src'],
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

    /**
     * @param list<string> $args
     */
    private function runGit(array $args, ?string $cwd = null): string
    {
        $process = new Process(['git', ...$args], $cwd ?? $this->tempRepoDir);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
