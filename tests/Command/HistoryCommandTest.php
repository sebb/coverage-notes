<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Console\Command\Command;

final class HistoryCommandTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-history');
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testDisplaysCoverageHistoryAndDeltas(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // Commit 1: 80%
        $this->commitFile('step1.txt', 'First commit', $storage, new CoverageSummary(new ItemMetrics(100, 80)));
        // Commit 2: 80% (0.00% delta)
        $this->commitFile('step2.txt', 'Unchanged coverage commit', $storage, new CoverageSummary(new ItemMetrics(100, 80)));
        // Commit 3: 75% (negative delta)
        $this->commitFile('step3.txt', 'Dropped coverage commit', $storage, new CoverageSummary(new ItemMetrics(100, 75)));
        // Commit 4: note without a coverage section (renders N/A and is skipped in delta walk-back)
        $this->commitFile('step4.txt', 'Docs commit without coverage section', $storage, null);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"future_metric":{"score":99}}', 'HEAD']);
        // Commit 5: 85% (positive delta vs commit 3)
        $this->commitFile('step5.txt', 'Improved coverage commit', $storage, new CoverageSummary(new ItemMetrics(100, 85)));

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        $exitCode = $tester->execute([
            '--limit' => '10',
            '--branch' => 'main',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();

        self::assertStringContainsString('Improved coverage commit', $display);
        self::assertStringContainsString('85.00%', $display);
        self::assertStringContainsString('+10.00%', $display);
        self::assertStringContainsString('Docs commit without coverage section', $display);
        self::assertStringContainsString('N/A', $display);
        self::assertStringContainsString('Dropped coverage commit', $display);
        self::assertStringContainsString('-5.00%', $display);
        self::assertStringContainsString('Unchanged coverage commit', $display);
        self::assertStringContainsString('0.00%', $display);
        self::assertStringContainsString('First commit', $display);

        $this->assertRowMatches($display, 'Improved coverage commit', '85.00%', '+10.00%');
        $this->assertRowMatches($display, 'Docs commit without coverage section', 'N/A', '-');
        $this->assertRowMatches($display, 'Dropped coverage commit', '75.00%', '-5.00%');
        $this->assertRowMatches($display, 'Unchanged coverage commit', '80.00%', '0.00%');
        $this->assertRowMatches($display, 'First commit', '80.00%', '-');
    }

    public function testFailsWhenBranchDoesNotExist(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $tester = TestContainerFactory::createCommandTester('history', $storage);

        $exitCode = $tester->execute([
            '--branch' => 'non-existent-branch',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Failed to read git log', $tester->getDisplay());
    }

    public function testDisplaysCommitRangeWithBaselineDeltaAndNoDefaultLimit(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $this->commitFile('c01.txt', 'Base commit 70', $storage, new CoverageSummary(new ItemMetrics(100, 70)));
        $this->git->runGit(['tag', '-a', 'v0.1.0', '-m', 'Release v0.1.0']);

        $this->commitFile('c02.txt', 'Range commit 02 no note', $storage, null);
        $this->commitFile('c03.txt', 'Range commit 03', $storage, new CoverageSummary(new ItemMetrics(100, 75)));

        for ($i = 4; $i <= 11; ++$i) {
            $covered = 75 + (($i - 3) * 2);
            $this->commitFile(
                sprintf('c%02d.txt', $i),
                sprintf('Range commit %02d', $i),
                $storage,
                new CoverageSummary(new ItemMetrics(100, $covered)),
            );
        }

        // C12: 95% (+4.00% over C11's 91%)
        $this->commitFile('c12.txt', 'Range commit 12', $storage, new CoverageSummary(new ItemMetrics(100, 95)));
        $this->git->runGit(['tag', '-a', 'v0.2.0', '-m', 'Release v0.2.0']);

        $tester = TestContainerFactory::createCommandTester('history', $storage);

        // 11 commits in v0.1.0..v0.2.0 should all appear without a --limit cap
        $exitCode = $tester->execute([
            'range' => 'v0.1.0..v0.2.0',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();

        self::assertStringNotContainsString('Base commit 70', $display);
        $this->assertRowMatches($display, 'Range commit 02 no note', 'N/A', '-');
        $this->assertRowMatches($display, 'Range commit 03', '75.00%', '+5.00%');
        $this->assertRowMatches($display, 'Range commit 12', '95.00%', '+4.00%');

        // Explicit --limit on a range caps displayed commits while still resolving baseline delta for the oldest row
        $limitedExit = $tester->execute([
            'range' => 'v0.1.0..v0.2.0',
            '--limit' => '2',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $limitedExit);
        $limitedDisplay = $tester->getDisplay();

        $this->assertRowMatches($limitedDisplay, 'Range commit 12', '95.00%', '+4.00%');
        $this->assertRowMatches($limitedDisplay, 'Range commit 11', '91.00%', '+2.00%');
        self::assertStringNotContainsString('Range commit 10', $limitedDisplay);

        // Multi-commit branch range main..feature distinguishes direct first-parent (97%) from merge-base (95%) and main tip (90%)
        $this->git->runGit(['checkout', '-b', 'feature']);
        $this->commitFile('feature1.txt', 'Feature commit 1', $storage, new CoverageSummary(new ItemMetrics(100, 97)));
        $this->commitFile('feature2.txt', 'Feature commit 2', $storage, new CoverageSummary(new ItemMetrics(100, 99)));
        $this->git->runGit(['checkout', 'main']);
        $this->commitFile('main-advance.txt', 'Main branch advance', $storage, new CoverageSummary(new ItemMetrics(100, 90)));

        $branchRangeExit = $tester->execute([
            'range' => 'main..feature',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $branchRangeExit);
        $branchRangeDisplay = $tester->getDisplay();

        $this->assertRowMatches($branchRangeDisplay, 'Feature commit 2', '99.00%', '+2.00%');
        $this->assertRowMatches($branchRangeDisplay, 'Feature commit 1', '97.00%', '+2.00%');
        self::assertStringNotContainsString('Main branch advance', $branchRangeDisplay);
        self::assertStringNotContainsString('Range commit 12', $branchRangeDisplay);

        $limitedBranchExit = $tester->execute([
            'range' => 'main..feature',
            '--limit' => '1',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $limitedBranchExit);
        $limitedBranchDisplay = $tester->getDisplay();
        $this->assertRowMatches($limitedBranchDisplay, 'Feature commit 2', '99.00%', '+2.00%');
        self::assertStringNotContainsString('Feature commit 1', $limitedBranchDisplay);
    }

    public function testComputesTrueAncestryDeltasForSymmetricDifference(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $this->commitFile('base.txt', 'Base commit', $storage, new CoverageSummary(new ItemMetrics(100, 50)), '2026-01-01T00:00:00Z');

        $this->git->runGit(['checkout', '-b', 'feature']);
        $this->commitFile('f0.txt', 'Feature f0 skipped', $storage, null, '2026-01-02T00:00:00Z');
        $this->commitFile('f1.txt', 'Feature f1', $storage, new CoverageSummary(new ItemMetrics(100, 60)), '2026-01-03T00:00:00Z');

        $this->git->runGit(['checkout', 'main']);
        $this->commitFile('m1.txt', 'Main m1', $storage, new CoverageSummary(new ItemMetrics(100, 70)), '2026-01-04T00:00:00Z');
        $this->commitFile('m2.txt', 'Main m2', $storage, new CoverageSummary(new ItemMetrics(100, 78)), '2026-01-05T00:00:00Z');

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        $exitCode = $tester->execute([
            'range' => 'main...feature',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();

        self::assertStringNotContainsString('Base commit', $display);
        $this->assertRowMatches($display, 'Main m2', '78.00%', '+8.00%');
        $this->assertRowMatches($display, 'Main m1', '70.00%', '+20.00%');
        $this->assertRowMatches($display, 'Feature f1', '60.00%', '+10.00%');
        $this->assertRowMatches($display, 'Feature f0 skipped', 'N/A', '-');
    }

    public function testFollowsFirstParentAcrossMerges(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $this->commitFile('base.txt', 'Base commit', $storage, new CoverageSummary(new ItemMetrics(100, 50)), '2026-01-01T00:00:00Z');
        $this->commitFile('c1.txt', 'Main c1', $storage, new CoverageSummary(new ItemMetrics(100, 55)), '2026-01-02T00:00:00Z');

        $this->git->runGit(['checkout', '-b', 'side', 'HEAD~1']);
        $this->commitFile('s1.txt', 'Side s1', $storage, new CoverageSummary(new ItemMetrics(100, 90)), '2026-01-03T00:00:00Z');

        $this->git->runGit(['checkout', 'main']);
        $this->git->runGit(
            ['merge', '--no-ff', 'side', '-m', 'Merge side'],
            env: ['GIT_AUTHOR_DATE' => '2026-01-04T00:00:00Z', 'GIT_COMMITTER_DATE' => '2026-01-04T00:00:00Z'],
        );
        $this->commitFile('x.txt', 'After merge X', $storage, new CoverageSummary(new ItemMetrics(100, 80)), '2026-01-05T00:00:00Z');

        $tester = TestContainerFactory::createCommandTester('history', $storage);

        // --limit=1 must walk --first-parent past the unannotated merge to Main c1 (55%), not Side s1 (90%)
        $limitedExit = $tester->execute([
            '--limit' => '1',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $limitedExit);
        $this->assertRowMatches($tester->getDisplay(), 'After merge X', '80.00%', '+25.00%');

        // Full history also preserves true first-parent deltas for both branches
        $fullExit = $tester->execute([
            '--limit' => '10',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $fullExit);
        $fullDisplay = $tester->getDisplay();
        $this->assertRowMatches($fullDisplay, 'After merge X', '80.00%', '+25.00%');
        $this->assertRowMatches($fullDisplay, 'Merge side', 'N/A', '-');
        $this->assertRowMatches($fullDisplay, 'Side s1', '90.00%', '+40.00%');
        $this->assertRowMatches($fullDisplay, 'Main c1', '55.00%', '+5.00%');
        $this->assertRowMatches($fullDisplay, 'Base commit', '50.00%', '-');
    }

    public function testWalkBackCutoffRendersDashBeyondFiftyCommits(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $this->commitFile('root.txt', 'Root base', $storage, new CoverageSummary(new ItemMetrics(100, 50)));

        for ($i = 1; $i <= GitNotesStorage::DEFAULT_MAX_WALK_BACK; ++$i) {
            $this->git->runGit(['commit', '--allow-empty', '-m', sprintf('Gap %02d', $i)]);
        }

        $this->git->runGit(['checkout', '-b', 'within-cutoff']);
        $this->commitFile('within.txt', 'Within cutoff', $storage, new CoverageSummary(new ItemMetrics(100, 80)));

        $this->git->runGit(['checkout', 'main']);
        $this->git->runGit(['commit', '--allow-empty', '-m', 'Gap 51']);
        $this->commitFile('beyond.txt', 'Beyond cutoff', $storage, new CoverageSummary(new ItemMetrics(100, 80)));

        $tester = TestContainerFactory::createCommandTester('history', $storage);

        $withinExit = $tester->execute([
            'range' => 'within-cutoff',
            '--limit' => '1',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $withinExit);
        $this->assertRowMatches($tester->getDisplay(), 'Within cutoff', '80.00%', '+30.00%');

        $beyondExit = $tester->execute([
            'range' => 'main',
            '--limit' => '1',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $beyondExit);
        $this->assertRowMatches($tester->getDisplay(), 'Beyond cutoff', '80.00%', '-');
    }

    public function testHandlesEmptyCommitRangePositionalSingleRefAndInvalidArguments(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        for ($i = 1; $i <= 12; ++$i) {
            $this->commitFile(
                sprintf('item%02d.txt', $i),
                sprintf('Commit %02d', $i),
                $storage,
                new CoverageSummary(new ItemMetrics(100, 70 + $i)),
            );
        }

        $tester = TestContainerFactory::createCommandTester('history', $storage);

        $emptyExit = $tester->execute([
            'range' => 'HEAD..HEAD',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $emptyExit);
        self::assertStringContainsString('No commits found.', $tester->getDisplay());

        // Single positional ref still defaults to 10 commits
        $singleRefExit = $tester->execute([
            'range' => 'main',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $singleRefExit);
        $singleRefDisplay = $tester->getDisplay();
        self::assertStringContainsString('Commit 12', $singleRefDisplay);
        self::assertStringContainsString('Commit 03', $singleRefDisplay);
        self::assertStringNotContainsString('Commit 02', $singleRefDisplay);
        self::assertStringNotContainsString('Commit 01', $singleRefDisplay);

        $conflictExit = $tester->execute([
            'range' => 'HEAD~1..HEAD',
            '--branch' => 'main',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $conflictExit);
        self::assertStringContainsString('Cannot specify both a commit range argument and the --branch option.', $tester->getDisplay());

        $optionLikeExit = $tester->execute([
            'range' => '--all',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $optionLikeExit);
        self::assertStringContainsString('Failed to read git log', $tester->getDisplay());
    }

    public function testDisplaysMultiMetricColumnsAndIndependentSectionWalkBack(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $complexity = static fn (int $cogMax, float $cogAvg): ComplexitySummary => new ComplexitySummary(
            new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 2,
                ncloc: 30,
                cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 4),
                cognitive: new ComplexityDistribution(total: (int) round($cogAvg * 2), avg: $cogAvg, max: $cogMax, hotspots: 0),
            ),
        );
        $types = static fn (int $typed, int $total): TypeCoverageSummary => new TypeCoverageSummary(
            new TypeCoverageMetrics(
                typed: $typed,
                total: $total,
                params: new TypeBucket($typed, $total),
                returns: new TypeBucket(0, 0),
                properties: new TypeBucket(0, 0),
                constants: new TypeBucket(0, 0),
            ),
        );

        // Commit 1: all sections (coverage 80%, cog max 8, types 80%)
        $this->commitSnapshot('m1.txt', 'Commit 1 full', $storage, new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(100, 80)),
            complexity: $complexity(8, 3.0),
            types: $types(8, 10),
        ));

        // Commit 2: AST-only backfill with same cog max 8 -> 0, types 85% -> +5.00%
        $this->commitSnapshot('m1b.txt', 'Commit 1b same cog', $storage, new QualitySnapshot(
            complexity: $complexity(8, 3.0),
            types: $types(17, 20),
        ));

        // Commit 3: AST-only backfill (no coverage; cog max 6 -> -2, types 90% -> +5%)
        $this->commitSnapshot('m2.txt', 'Commit 2 ast only', $storage, new QualitySnapshot(
            complexity: $complexity(6, 2.5),
            types: $types(9, 10),
        ));

        // Commit 4: coverage-only (85% -> walks back over AST-only commits to Commit 1 for +5.00%; cog/types N/A)
        $this->commitSnapshot('m3.txt', 'Commit 3 coverage only', $storage, new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(100, 85)),
        ));

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        $exitCode = $tester->execute([
            '--limit' => '10',
            '--no-fetch' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Test Δ', $display);
        self::assertStringContainsString('Cognitive (Max/Avg)', $display);
        self::assertStringContainsString('Cog Δ', $display);
        self::assertStringContainsString('Types Δ', $display);

        $this->assertMultiRowMatches($display, 'Commit 3 coverage only', '85.00%', '+5.00%', 'N/A', '-', 'N/A', '-');
        $this->assertMultiRowMatches($display, 'Commit 2 ast only', 'N/A', '-', '6 / 2.50', '-2', '90.00%', '+5.00%');
        $this->assertMultiRowMatches($display, 'Commit 1b same cog', 'N/A', '-', '8 / 3.00', '0', '85.00%', '+5.00%');
        $this->assertMultiRowMatches($display, 'Commit 1 full', '80.00%', '-', '8 / 3.00', '-', '80.00%', '-');
    }

    public function testDisplaysDefaultCoverageColumnsWhenNoCommitsHaveNotes(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->commitFile('plain.txt', 'Commit without note', $storage, null);

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        $exitCode = $tester->execute(['--no-fetch' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Test Coverage', $display);
        $this->assertRowMatches($display, 'Commit without note', 'N/A', '-');
    }

    private function assertMultiRowMatches(
        string $display,
        string $subject,
        string $cov,
        string $covDelta,
        string $cog,
        string $cogDelta,
        string $types,
        string $typesDelta,
    ): void {
        foreach (explode("\n", $display) as $line) {
            if (!str_starts_with($line, '|')) {
                continue;
            }

            $cells = array_map('trim', explode('|', $line));
            if (($cells[10] ?? '') === $subject) {
                self::assertSame($cov, $cells[3] ?? null);
                self::assertSame($covDelta, $cells[4] ?? null);
                self::assertSame($cog, $cells[6] ?? null);
                self::assertSame($cogDelta, $cells[7] ?? null);
                self::assertSame($types, $cells[8] ?? null);
                self::assertSame($typesDelta, $cells[9] ?? null);

                return;
            }
        }

        self::fail(sprintf('Could not find multi-metric row for "%s" in:%s%s', $subject, PHP_EOL, $display));
    }

    private function commitSnapshot(
        string $filename,
        string $message,
        GitNotesStorage $storage,
        QualitySnapshot $snapshot,
    ): void {
        file_put_contents($this->git->repoDir . '/' . $filename, $message . "\n");
        $this->git->runGit(['add', $filename]);
        $this->git->runGit(['commit', '-m', $message]);
        $storage->recordNote($snapshot);
    }

    private function assertRowMatches(string $display, string $subject, string $expectedCoverage, string $expectedDelta): void
    {
        foreach (explode("\n", $display) as $line) {
            if (!str_starts_with($line, '|')) {
                continue;
            }

            $cells = array_map('trim', explode('|', $line));
            if (($cells[6] ?? '') === $subject) {
                self::assertSame($expectedCoverage, $cells[3] ?? null, sprintf('Unexpected coverage for "%s"', $subject));
                self::assertSame($expectedDelta, $cells[4] ?? null, sprintf('Unexpected delta for "%s"', $subject));

                return;
            }
        }

        self::fail(sprintf('Could not find table row for subject "%s" in output:%s%s', $subject, PHP_EOL, $display));
    }

    private function commitFile(
        string $filename,
        string $message,
        GitNotesStorage $storage,
        ?CoverageSummary $summary,
        ?string $date = null,
    ): void {
        file_put_contents($this->git->repoDir . '/' . $filename, $message . "\n");
        $this->git->runGit(['add', $filename]);
        $env = $date !== null ? ['GIT_AUTHOR_DATE' => $date, 'GIT_COMMITTER_DATE' => $date] : null;
        $this->git->runGit(['commit', '-m', $message], env: $env);

        if ($summary !== null) {
            $storage->recordNote(new QualitySnapshot(coverage: $summary));
        }
    }

    public function testHistoryUsesProjectConfigRefAndCliOverride(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        file_put_contents($this->git->repoDir . '/file.txt', "v1\n");
        $this->git->runGit(['add', 'file.txt']);
        $this->git->runGit(['commit', '-m', 'Commit with custom ref']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 8))), 'HEAD', 'custom-ref');

        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'ref' => 'custom-ref',
        ], JSON_THROW_ON_ERROR));

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--limit' => '1',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('80.00%', $tester->getDisplay());

        // CLI --ref overrides quality-notes.json
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--limit' => '1',
            '--ref' => 'quality',
            '--no-fetch' => true,
        ]));
        self::assertStringNotContainsString('80.00%', $tester->getDisplay());
    }

    public function testDisplaysMixedTypeCountInHistoryWhenNonZero(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->commitSnapshot('m1.txt', 'Commit with mixed', $storage, new QualitySnapshot(
            types: new TypeCoverageSummary(new TypeCoverageMetrics(
                typed: 10,
                total: 10,
                params: new TypeBucket(10, 10, mixed: 3),
                returns: new TypeBucket(0, 0, mixed: 0),
                properties: new TypeBucket(0, 0, mixed: 0),
                constants: new TypeBucket(0, 0, mixed: 0),
                mixed: 3,
            )),
        ));

        $tester = TestContainerFactory::createCommandTester('history', $storage);
        self::assertSame(Command::SUCCESS, $tester->execute([
            '--limit' => '1',
            '--no-fetch' => true,
        ]));

        self::assertStringContainsString('100.00% (3 mixed)', $tester->getDisplay());
    }
}
