<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'history',
    description: 'Display recent commits or a commit range alongside their quality evolution.',
)]
final readonly class HistoryCommand
{
    public function __construct(
        private ?GitNotesStorage $storage = null,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'Git commit reference or double-/triple-dot range to inspect (e.g. "v0.1.0..v0.2.0", "main..HEAD", "main...feature")')]
        ?string $range = null,
        #[Option(description: 'Maximum number of commits to inspect (defaults to 10 unless a double-/triple-dot range is given)', shortcut: 'l')]
        ?int $limit = null,
        #[Option(description: 'Branch or commit reference to inspect (defaults to "HEAD"; cannot be combined with the range argument)', shortcut: 'b')]
        ?string $branch = null,
        #[Option(description: 'Git notes ref namespace (e.g. "quality" for refs/notes/quality)')]
        string $ref = GitNotesStorage::DEFAULT_NOTES_REF,
        #[Option(description: 'Git remote name for fetching notes')]
        string $remote = 'origin',
        #[Option(description: 'Fetch quality notes from the remote before inspecting history')]
        bool $fetch = true,
    ): int {
        try {
            $target = HistoryTarget::resolve($range, $branch, $limit);
        } catch (InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        $storage = $this->storage ?? new GitNotesStorage();

        try {
            if ($fetch && !$storage->fetchNotes($ref, $remote)) {
                throw new RuntimeException(sprintf('Failed to synchronize quality notes from remote "%s".', $remote));
            }

            $entries = $storage->getHistory($target->limit, $target->revisionRange, $ref);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        if ($entries === []) {
            $output->writeln('<comment>No commits found.</comment>');

            return Command::SUCCESS;
        }

        $hasCoverage = false;
        $hasComplexity = false;
        $hasTypes = false;

        /** @var array<string, HistoryEntry> $entriesBySha */
        $entriesBySha = [];
        foreach ($entries as $entry) {
            $entriesBySha[$entry->commitSha] = $entry;
            $hasCoverage = $hasCoverage || $entry->snapshot?->coverage !== null;
            $hasComplexity = $hasComplexity || $entry->snapshot?->complexity !== null;
            $hasTypes = $hasTypes || $entry->snapshot?->types !== null;
        }

        if (!$hasCoverage && !$hasComplexity && !$hasTypes) {
            $hasCoverage = true;
        }

        $headers = ['Commit', 'Date'];
        if ($hasCoverage) {
            $headers[] = 'Coverage';
            $headers[] = $hasComplexity || $hasTypes ? 'Cov Δ' : 'Delta';
            $headers[] = 'Statements';
        }
        if ($hasComplexity) {
            $headers[] = 'Cognitive (Max/Avg)';
            $headers[] = 'Cog Δ';
        }
        if ($hasTypes) {
            $headers[] = 'Types';
            $headers[] = 'Types Δ';
        }
        $headers[] = 'Subject';

        $table = new Table($output);
        $table->setHeaders($headers);

        /** @var array<string, ?QualitySnapshot> $externalBaselineCache */
        $externalBaselineCache = [];

        foreach ($entries as $entry) {
            $row = [
                sprintf('<comment>%s</comment>', $entry->shortSha),
                $entry->committedAt,
            ];

            if ($hasCoverage) {
                $coverage = $entry->snapshot?->coverage;
                if ($coverage === null) {
                    $row[] = '<fg=gray>N/A</>';
                    $row[] = '<fg=gray>-</>';
                    $row[] = '<fg=gray>-</>';
                } else {
                    $prevSnapshot = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Coverage, $externalBaselineCache);
                    /** @var ?CoverageSummary $prevCoverage */
                    $prevCoverage = $prevSnapshot?->coverage;
                    $deltaStr = '<fg=gray>-</>';
                    if ($prevCoverage !== null) {
                        $delta = round($coverage->project->percentage - $prevCoverage->project->percentage, 2);
                        $deltaStr = $this->formatPercentDelta($delta);
                    }

                    $row[] = sprintf('<options=bold>%.2f%%</>', $coverage->project->percentage);
                    $row[] = $deltaStr;
                    $row[] = sprintf('%d/%d', $coverage->project->covered, $coverage->project->statements);
                }
            }

            if ($hasComplexity) {
                $complexity = $entry->snapshot?->complexity;
                if ($complexity === null) {
                    $row[] = '<fg=gray>N/A</>';
                    $row[] = '<fg=gray>-</>';
                } else {
                    $prevSnapshot = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Complexity, $externalBaselineCache);
                    /** @var ?ComplexitySummary $prevComplexity */
                    $prevComplexity = $prevSnapshot?->complexity;
                    $deltaStr = '<fg=gray>-</>';
                    if ($prevComplexity !== null) {
                        $delta = $complexity->project->cognitive->max - $prevComplexity->project->cognitive->max;
                        $deltaStr = $this->formatIntDelta($delta, lowerIsBetter: true);
                    }

                    $row[] = sprintf('<options=bold>%d</> / %.2f', $complexity->project->cognitive->max, $complexity->project->cognitive->avg);
                    $row[] = $deltaStr;
                }
            }

            if ($hasTypes) {
                $types = $entry->snapshot?->types;
                if ($types === null) {
                    $row[] = '<fg=gray>N/A</>';
                    $row[] = '<fg=gray>-</>';
                } else {
                    $prevSnapshot = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Types, $externalBaselineCache);
                    /** @var ?TypeCoverageSummary $prevTypes */
                    $prevTypes = $prevSnapshot?->types;
                    $deltaStr = '<fg=gray>-</>';
                    if ($prevTypes !== null) {
                        $delta = round($types->project->percentage - $prevTypes->project->percentage, 2);
                        $deltaStr = $this->formatPercentDelta($delta);
                    }

                    $row[] = sprintf('<options=bold>%.2f%%</>', $types->project->percentage);
                    $row[] = $deltaStr;
                }
            }

            $row[] = $entry->subject;
            $table->addRow($row);
        }

        $table->render();

        return Command::SUCCESS;
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     */
    private function findPreviousSnapshot(
        HistoryEntry $entry,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        MetricSection $section,
        array &$externalBaselineCache,
    ): ?QualitySnapshot {
        $cursor = $entry->firstParentSha;
        while ($cursor !== null && isset($entriesBySha[$cursor])) {
            $candidate = $entriesBySha[$cursor];
            if ($candidate->snapshot !== null && $candidate->snapshot->hasSection($section)) {
                return $candidate->snapshot;
            }

            $cursor = $candidate->firstParentSha;
        }

        if ($cursor !== null) {
            $cacheKey = $cursor . ':' . $section->value;
            if (!array_key_exists($cacheKey, $externalBaselineCache)) {
                $externalBaselineCache[$cacheKey] = $storage->resolveBaseline(
                    $cursor,
                    BaselineResolutionStrategy::Direct,
                    $ref,
                    GitNotesStorage::DEFAULT_MAX_WALK_BACK,
                    firstParentOnly: true,
                    requiredSection: $section,
                )?->snapshot;
            }

            return $externalBaselineCache[$cacheKey];
        }

        return null;
    }

    private function formatPercentDelta(float $delta): string
    {
        if ($delta > 0.0) {
            return sprintf('<fg=green>+%.2f%%</>', $delta);
        }

        if ($delta < 0.0) {
            return sprintf('<fg=red>%.2f%%</>', $delta);
        }

        return '<fg=gray>0.00%</>';
    }

    private function formatIntDelta(int $delta, bool $lowerIsBetter): string
    {
        if ($delta === 0) {
            return '<fg=gray>0</>';
        }

        $color = ($lowerIsBetter ? $delta < 0 : $delta > 0) ? 'green' : 'red';
        $sign = $delta > 0 ? '+' : '';

        return sprintf('<fg=%s>%s%d</>', $color, $sign, $delta);
    }
}
