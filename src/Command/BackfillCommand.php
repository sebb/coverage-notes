<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use RuntimeException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use Throwable;

#[AsCommand(
    name: 'backfill',
    description: 'Backfill missing quality notes on recent commits or a commit range using a temporary Git worktree.',
)]
final readonly class BackfillCommand
{
    private const string DEFAULT_COVERAGE_COMMAND = 'XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml';

    public function __construct(
        private CloverParser $parser = new CloverParser(),
        private ?GitNotesStorage $storage = null,
        private SourceAnalyzer $sourceAnalyzer = new SourceAnalyzer(),
    ) {
    }

    /**
     * @param list<string> $source
     */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'Git commit reference or double-/triple-dot range to inspect (e.g. "v0.1.0..v0.2.0", "main..HEAD", "main...feature")')]
        ?string $range = null,
        #[Option(description: 'Maximum number of commits to inspect (defaults to 10 unless a double-/triple-dot range is given)', shortcut: 'l')]
        ?int $limit = null,
        #[Option(description: 'Branch or commit reference to inspect (defaults to "HEAD"; cannot be combined with the range argument)', shortcut: 'b')]
        ?string $branch = null,
        #[Option(description: 'PHP source file or directory to analyze for complexity and type coverage without running tests (repeatable)')]
        array $source = [],
        #[Option(description: 'Shell command to generate the Clover XML file in the worktree (defaults to PHPUnit when --source is not used)', shortcut: 'c')]
        ?string $command = null,
        #[Option(description: 'Relative path to the Clover XML file generated inside the worktree')]
        string $clover = 'coverage.xml',
        #[Option(description: 'Recompute and overwrite commits that already have the requested quality sections', shortcut: 'f')]
        bool $force = false,
        #[Option(description: 'Git notes ref namespace (e.g. "quality" for refs/notes/quality)')]
        string $ref = GitNotesStorage::DEFAULT_NOTES_REF,
        #[Option(description: 'Git remote name for fetching and pushing notes')]
        string $remote = 'origin',
        #[Option(description: 'Fetch quality notes from the remote before backfilling')]
        bool $fetch = true,
        #[Option(description: 'Push the updated quality notes ref to the remote repository after backfilling', shortcut: 'p')]
        bool $push = false,
    ): int {
        try {
            $target = HistoryTarget::resolve($range, $branch, $limit);
        } catch (InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        $runCoverage = $source === [] || $command !== null;
        $coverageCommand = $command ?? self::DEFAULT_COVERAGE_COMMAND;
        $runAst = $source !== [];

        $storage = $this->storage ?? new GitNotesStorage();
        $repositoryRoot = $storage->getRepositoryRoot();

        try {
            $normalizedSources = $runAst ? $this->normalizeSourcePaths($source, $repositoryRoot) : [];
        } catch (InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        try {
            if ($fetch && !$storage->fetchNotes($ref, $remote)) {
                throw new RuntimeException(sprintf('Failed to synchronize quality notes from remote "%s".', $remote));
            }

            $entries = $storage->getHistory($target->limit, $target->revisionRange, $ref, !$force);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        if ($entries === []) {
            $output->writeln('<comment>No commits found.</comment>');

            return Command::SUCCESS;
        }

        $targets = array_reverse(array_values(array_filter(
            $entries,
            static function (HistoryEntry $entry) use ($force, $runCoverage, $runAst): bool {
                if ($force) {
                    return true;
                }

                $snapshot = $entry->snapshot;
                if ($snapshot === null) {
                    return true;
                }

                if ($runCoverage && !$snapshot->hasSection(MetricSection::Coverage)) {
                    return true;
                }

                if ($runAst && (!$snapshot->hasSection(MetricSection::Complexity) || !$snapshot->hasSection(MetricSection::Types))) {
                    return true;
                }

                return false;
            },
        )));

        $recordedCount = 0;

        if ($targets === []) {
            $output->writeln('<info>All inspected commits already have quality notes.</info>');
        } else {
            foreach ($targets as $entry) {
                $worktreeDir = sys_get_temp_dir() . '/quality-notes-worktree-' . bin2hex(random_bytes(6));

                try {
                    $storage->addWorktree($worktreeDir, $entry->commitSha);

                    $coverageSummary = null;
                    if ($runCoverage) {
                        $this->prepareWorktreeVendor($repositoryRoot, $worktreeDir);

                        $process = Process::fromShellCommandline($coverageCommand, $worktreeDir, null, null, null);
                        $process->run();

                        $cloverPath = $worktreeDir . '/' . ltrim($clover, '/');
                        if (!$process->isSuccessful() || !is_file($cloverPath)) {
                            $output->writeln(sprintf(
                                '<comment>Skipping %s (%s): test command failed or "%s" was not generated.</comment>',
                                $entry->shortSha,
                                $entry->subject,
                                $clover,
                            ));
                            continue;
                        }

                        $coverageSummary = $this->parser->parseFile($cloverPath, $worktreeDir);
                    }

                    $analysis = null;
                    if ($runAst) {
                        $existingSources = array_values(array_filter(
                            $normalizedSources,
                            static fn (string $path): bool => file_exists($path === '.' ? $worktreeDir : $worktreeDir . '/' . $path),
                        ));

                        if ($existingSources !== []) {
                            $analysis = $this->sourceAnalyzer->analyze($existingSources, $worktreeDir);
                        } elseif (!$runCoverage) {
                            $output->writeln(sprintf(
                                '<comment>Skipping %s (%s): none of the specified source paths exist at this commit.</comment>',
                                $entry->shortSha,
                                $entry->subject,
                            ));
                            continue;
                        }
                    }

                    $storage->recordNote(
                        new QualitySnapshot(
                            coverage: $coverageSummary,
                            complexity: $analysis?->complexity,
                            types: $analysis?->types,
                        ),
                        $entry->commitSha,
                        $ref,
                    );
                    ++$recordedCount;

                    $details = [];
                    if ($coverageSummary !== null) {
                        $details[] = sprintf('%.2f%% (%d/%d statements)', $coverageSummary->project->percentage, $coverageSummary->project->covered, $coverageSummary->project->statements);
                    }
                    if ($analysis !== null) {
                        $details[] = sprintf(
                            'cognitive max %d / avg %.2f, types %.2f%%',
                            $analysis->complexity->project->cognitive->max,
                            $analysis->complexity->project->cognitive->avg,
                            $analysis->types->project->percentage,
                        );
                    }

                    $output->writeln(sprintf(
                        '<info>Recorded quality note on</info> <comment>%s</comment> <info>(%s): %s.</info>',
                        $entry->shortSha,
                        $entry->subject,
                        implode('; ', $details),
                    ));
                } catch (Throwable $e) {
                    $output->writeln(sprintf('<comment>Skipping %s (%s): %s</comment>', $entry->shortSha, $entry->subject, $e->getMessage()));
                } finally {
                    $storage->removeWorktree($worktreeDir);
                }
            }
        }

        if ($push && ($recordedCount > 0 || $targets === [])) {
            try {
                $storage->pushNotes($ref, $remote);
                $output->writeln(sprintf('<info>Pushed refs/notes/%s to %s.</info>', ltrim($ref, '/'), $remote));
            } catch (Throwable $e) {
                $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }

    private function prepareWorktreeVendor(string $repositoryRoot, string $worktreeDir): void
    {
        $vendorDir = $repositoryRoot . '/vendor';
        $worktreeVendor = $worktreeDir . '/vendor';

        if (!is_dir($worktreeVendor) && !is_link($worktreeVendor) && is_dir($vendorDir)) {
            (new Process(['cp', '-a', $vendorDir, $worktreeVendor]))->mustRun();
        }

        if (!is_file($worktreeDir . '/composer.json')) {
            return;
        }

        if (
            !is_dir($worktreeVendor)
            || $this->fileHash($worktreeDir . '/composer.json') !== $this->fileHash($repositoryRoot . '/composer.json')
            || $this->fileHash($worktreeDir . '/composer.lock') !== $this->fileHash($repositoryRoot . '/composer.lock')
        ) {
            $composerCommand = is_file($worktreeDir . '/composer.lock')
                ? ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts']
                : ['composer', 'dump-autoload', '--no-interaction', '--no-scripts'];

            (new Process($composerCommand, $worktreeDir))->mustRun();
        }
    }

    private function fileHash(string $path): ?string
    {
        return is_file($path) ? (md5_file($path) ?: null) : null;
    }

    /**
     * @param list<string> $source
     *
     * @return list<string>
     */
    private function normalizeSourcePaths(array $source, string $repositoryRoot): array
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $repositoryRoot), '/');
        $realRoot = realpath($normalizedRoot);
        $normalizedRealRoot = $realRoot !== false ? rtrim(str_replace('\\', '/', $realRoot), '/') : null;
        $roots = array_values(array_unique(array_filter(
            [$normalizedRoot, $normalizedRealRoot],
            static fn (?string $root): bool => $root !== null && $root !== '',
        )));

        $normalized = [];

        foreach ($source as $rawPath) {
            $candidate = str_replace('\\', '/', $rawPath);
            if (str_starts_with($candidate, '/') || preg_match('/^[A-Za-z]:\//', $candidate) === 1) {
                $resolved = realpath($candidate);
                $checkPath = $resolved !== false ? str_replace('\\', '/', $resolved) : rtrim($candidate, '/');
                $relative = null;

                foreach ($roots as $root) {
                    if ($checkPath === $root) {
                        $relative = '.';
                        break;
                    }

                    if (str_starts_with($checkPath, $root . '/')) {
                        $relative = substr($checkPath, strlen($root) + 1);
                        break;
                    }
                }

                if ($relative === null) {
                    throw new InvalidArgumentException(sprintf('Source path "%s" must be inside the repository root.', $rawPath));
                }
            } else {
                $relative = $candidate;
            }

            if (preg_match('#(^|/)\.\.(/|$)#', $relative) === 1) {
                throw new InvalidArgumentException(sprintf('Source path "%s" cannot traverse outside the repository root.', $rawPath));
            }

            $cleaned = trim((string) preg_replace('#^(\./)+#', '', $relative), '/');
            $normalized[] = $cleaned === '' ? '.' : $cleaned;
        }

        return $normalized;
    }
}
