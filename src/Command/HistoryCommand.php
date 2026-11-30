<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use RuntimeException;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'history',
    description: 'Display recent commits or a commit range alongside their coverage evolution.',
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

        $table = new Table($output);
        $table->setHeaders(['Commit', 'Date', 'Coverage', 'Delta', 'Statements', 'Subject']);

        /** @var array<string, HistoryEntry> $entriesBySha */
        $entriesBySha = [];
        foreach ($entries as $entry) {
            $entriesBySha[$entry->commitSha] = $entry;
        }

        /** @var array<string, ?CoverageSummary> $externalBaselineCache */
        $externalBaselineCache = [];

        foreach ($entries as $entry) {
            $summary = $entry->snapshot?->coverage;

            if ($summary === null) {
                $table->addRow([
                    sprintf('<comment>%s</comment>', $entry->shortSha),
                    $entry->committedAt,
                    '<fg=gray>N/A</>',
                    '<fg=gray>-</>',
                    '<fg=gray>-</>',
                    $entry->subject,
                ]);
                continue;
            }

            // Walk the commit's first-parent chain inside the displayed entries first,
            // then fall back to a --first-parent lookup if the chain exits the displayed set.
            $previousSummary = null;
            $cursor = $entry->firstParentSha;
            while ($cursor !== null && isset($entriesBySha[$cursor])) {
                $candidate = $entriesBySha[$cursor];
                if ($candidate->snapshot?->coverage !== null) {
                    $previousSummary = $candidate->snapshot->coverage;
                    break;
                }

                $cursor = $candidate->firstParentSha;
            }

            if ($previousSummary === null && $cursor !== null) {
                if (!array_key_exists($cursor, $externalBaselineCache)) {
                    $externalBaselineCache[$cursor] = $storage->resolveBaseline(
                        $cursor,
                        BaselineResolutionStrategy::Direct,
                        $ref,
                        GitNotesStorage::DEFAULT_MAX_WALK_BACK,
                        firstParentOnly: true,
                        requiredSection: MetricSection::Coverage,
                    )?->snapshot->coverage;
                }

                $previousSummary = $externalBaselineCache[$cursor];
            }

            $deltaStr = '<fg=gray>-</>';
            if ($previousSummary !== null) {
                $delta = round($summary->project->percentage - $previousSummary->project->percentage, 2);
                if ($delta > 0.0) {
                    $deltaStr = sprintf('<fg=green>+%.2f%%</>', $delta);
                } elseif ($delta < 0.0) {
                    $deltaStr = sprintf('<fg=red>%.2f%%</>', $delta);
                } else {
                    $deltaStr = '<fg=gray>0.00%</>';
                }
            }

            $table->addRow([
                sprintf('<comment>%s</comment>', $entry->shortSha),
                $entry->committedAt,
                sprintf('<options=bold>%.2f%%</>', $summary->project->percentage),
                $deltaStr,
                sprintf('%d/%d', $summary->project->covered, $summary->project->statements),
                $entry->subject,
            ]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
