<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Config\ProjectConfigLoader;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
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
        private GitNotesStorageFactoryInterface $storageFactory,
        private ProjectConfigLoader $configLoader,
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
        #[Option(description: 'Path to a quality-notes JSON configuration file')]
        ?string $config = null,
        #[Option(description: 'Git notes ref namespace (e.g. "quality" for refs/notes/quality, default: "quality")')]
        ?string $ref = null,
        #[Option(description: 'Git remote name for fetching notes (default: "origin")')]
        ?string $remote = null,
        #[Option(description: 'Fetch quality notes from the remote before inspecting history')]
        bool $fetch = true,
    ): int {
        $storage = $this->storageFactory->create();

        try {
            $target = HistoryTarget::resolve($range, $branch, $limit);
            $projectConfig = $this->configLoader->loadForStorage($config, $storage);
            $effectiveRef = $projectConfig->resolveRef($ref);
            $effectiveRemote = $projectConfig->resolveRemote($remote);

            if ($fetch) {
                $storage->fetchNotes($effectiveRef, $effectiveRemote);
            }

            $entries = $storage->getHistory($target->limit, $target->revisionRange, $effectiveRef);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        if ($entries === []) {
            $output->writeln('<comment>No commits found.</comment>');

            return Command::SUCCESS;
        }

        $entriesBySha = $this->indexEntriesBySha($entries);
        [$hasCoverage, $hasComplexity, $hasTypes] = $this->detectVisibleSections($entries);

        $table = new Table($output);
        $table->setHeaders($this->buildHeaders($hasCoverage, $hasComplexity, $hasTypes));

        /** @var array<string, ?QualitySnapshot> $externalBaselineCache */
        $externalBaselineCache = [];

        foreach ($entries as $entry) {
            $table->addRow($this->buildRow(
                $entry,
                $hasCoverage,
                $hasComplexity,
                $hasTypes,
                $entriesBySha,
                $storage,
                $effectiveRef,
                $externalBaselineCache,
            ));
        }

        $table->render();

        return Command::SUCCESS;
    }

    /**
     * @param list<HistoryEntry> $entries
     *
     * @return array<string, HistoryEntry>
     */
    private function indexEntriesBySha(array $entries): array
    {
        $entriesBySha = [];
        foreach ($entries as $entry) {
            $entriesBySha[$entry->commitSha] = $entry;
        }

        return $entriesBySha;
    }

    /**
     * @param list<HistoryEntry> $entries
     *
     * @return array{bool, bool, bool}
     */
    private function detectVisibleSections(array $entries): array
    {
        $hasCoverage = false;
        $hasComplexity = false;
        $hasTypes = false;

        foreach ($entries as $entry) {
            $hasCoverage = $hasCoverage || $entry->snapshot?->coverage !== null;
            $hasComplexity = $hasComplexity || $entry->snapshot?->complexity !== null;
            $hasTypes = $hasTypes || $entry->snapshot?->types !== null;
        }

        if (!$hasCoverage && !$hasComplexity && !$hasTypes) {
            $hasCoverage = true;
        }

        return [$hasCoverage, $hasComplexity, $hasTypes];
    }

    /**
     * @return list<string>
     */
    private function buildHeaders(bool $hasCoverage, bool $hasComplexity, bool $hasTypes): array
    {
        $headers = ['Commit', 'Date'];

        if ($hasCoverage) {
            $headers[] = 'Test Coverage';
            $headers[] = $hasComplexity || $hasTypes ? 'Test Δ' : 'Delta';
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

        return $headers;
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     *
     * @return list<string>
     */
    private function buildRow(
        HistoryEntry $entry,
        bool $hasCoverage,
        bool $hasComplexity,
        bool $hasTypes,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        array &$externalBaselineCache,
    ): array {
        $row = [
            sprintf('<comment>%s</comment>', $entry->shortSha),
            $entry->committedAt,
        ];

        if ($hasCoverage) {
            array_push($row, ...$this->buildCoverageCells($entry, $entriesBySha, $storage, $ref, $externalBaselineCache));
        }

        if ($hasComplexity) {
            array_push($row, ...$this->buildComplexityCells($entry, $entriesBySha, $storage, $ref, $externalBaselineCache));
        }

        if ($hasTypes) {
            array_push($row, ...$this->buildTypesCells($entry, $entriesBySha, $storage, $ref, $externalBaselineCache));
        }

        $row[] = $entry->subject;

        return $row;
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     *
     * @return list<string>
     */
    private function buildCoverageCells(
        HistoryEntry $entry,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        array &$externalBaselineCache,
    ): array {
        $coverage = $entry->snapshot?->coverage;
        if ($coverage === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>', '<fg=gray>-</>'];
        }

        $prevCoverage = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Coverage, $externalBaselineCache)?->coverage;
        $deltaStr = $prevCoverage !== null
            ? $this->formatPercentDelta(round($coverage->project->percentage - $prevCoverage->project->percentage, 2))
            : '<fg=gray>-</>';

        return [
            sprintf('<options=bold>%.2f%%</>', $coverage->project->percentage),
            $deltaStr,
            sprintf('%d/%d', $coverage->project->covered, $coverage->project->statements),
        ];
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     *
     * @return list<string>
     */
    private function buildComplexityCells(
        HistoryEntry $entry,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        array &$externalBaselineCache,
    ): array {
        $complexity = $entry->snapshot?->complexity;
        if ($complexity === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>'];
        }

        $prevComplexity = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Complexity, $externalBaselineCache)?->complexity;
        $deltaStr = $prevComplexity !== null
            ? $this->formatIntDelta($complexity->project->cognitive->max - $prevComplexity->project->cognitive->max, lowerIsBetter: true)
            : '<fg=gray>-</>';

        return [
            sprintf('<options=bold>%d</> / %.2f', $complexity->project->cognitive->max, $complexity->project->cognitive->avg),
            $deltaStr,
        ];
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     *
     * @return list<string>
     */
    private function buildTypesCells(
        HistoryEntry $entry,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        array &$externalBaselineCache,
    ): array {
        $types = $entry->snapshot?->types;
        if ($types === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>'];
        }

        $prevTypes = $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Types, $externalBaselineCache)?->types;
        $deltaStr = $prevTypes !== null
            ? $this->formatPercentDelta(round($types->project->percentage - $prevTypes->project->percentage, 2))
            : '<fg=gray>-</>';

        $mixedSuffix = ($types->project->mixed ?? 0) > 0
            ? sprintf(' <fg=gray>(%d mixed)</>', $types->project->mixed)
            : '';

        return [
            sprintf('<options=bold>%.2f%%</>%s', $types->project->percentage, $mixedSuffix),
            $deltaStr,
        ];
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
