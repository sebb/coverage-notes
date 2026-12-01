<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;

final readonly class GitNotesStorage
{
    public const string DEFAULT_NOTES_REF = 'quality';
    public const int DEFAULT_MAX_WALK_BACK = 50;

    private QualitySerializer $serializer;

    public function __construct(
        private ?string $workingDirectory = null,
        ?QualitySerializer $serializer = null,
    ) {
        $this->serializer = $serializer ?? QualitySerializer::createDefault();
    }

    public function fetchNotes(
        string $notesRef = self::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $remoteTrackingRef = sprintf('refs/notes/origin-%s', ltrim($notesRef, '/'));

        $fetchProcess = $this->createProcess([
            'git',
            'fetch',
            $remoteAuth->remoteUrl ?? $remote,
            sprintf('+%s:%s', $normalizedRef, $remoteTrackingRef),
        ], $this->gitNetworkEnv($remoteAuth));
        $fetchProcess->run();

        if (!$fetchProcess->isSuccessful()) {
            if (str_contains($fetchProcess->getErrorOutput(), "couldn't find remote ref")) {
                return;
            }

            $this->throwSyncFailure($remote, $fetchProcess, $remoteAuth);
        }

        $this->mergeRemoteNotes($notesRef, $remoteTrackingRef, $fallbackAuthor);

        $mergeProcess = $this->createProcess([
            'git',
            ...$this->gitAuthorArgs($fallbackAuthor),
            'notes',
            sprintf('--ref=%s', $notesRef),
            'merge',
            '-s',
            'ours',
            $remoteTrackingRef,
        ]);
        $mergeProcess->run();

        if (!$mergeProcess->isSuccessful()) {
            $this->throwSyncFailure($remote, $mergeProcess, $remoteAuth);
        }
    }

    public function getRemoteUrl(string $remote = 'origin'): ?string
    {
        $process = $this->createProcess(['git', 'remote', 'get-url', $remote]);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $url = trim($process->getOutput());

        return $url !== '' ? $url : null;
    }

    public function fetchBranchRef(
        string $branch,
        string $remote = 'origin',
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedBranch = ltrim($branch, '/');
        if (str_starts_with($normalizedBranch, 'refs/heads/')) {
            $normalizedBranch = substr($normalizedBranch, strlen('refs/heads/'));
        }

        $fetchProcess = $this->createProcess([
            'git',
            'fetch',
            $remoteAuth->remoteUrl ?? $remote,
            sprintf('+refs/heads/%s:refs/remotes/%s/%s', $normalizedBranch, $remote, $normalizedBranch),
        ], $this->gitNetworkEnv($remoteAuth));
        $fetchProcess->run();

        if (!$fetchProcess->isSuccessful()) {
            $errorOutput = $this->redactSecret(
                trim($fetchProcess->getErrorOutput() ?: $fetchProcess->getOutput()),
                $remoteAuth,
            );
            $suffix = $errorOutput !== '' ? ': ' . $errorOutput : '';

            throw new RuntimeException(sprintf('Failed to fetch base branch "%s" from remote "%s"%s', $normalizedBranch, $remote, $suffix));
        }
    }

    private function mergeRemoteNotes(string $notesRef, string $remoteTrackingRef, ?GitAuthor $fallbackAuthor = null): void
    {
        $localBlobs = $this->listNoteBlobs($notesRef);
        $remoteBlobs = $this->listNoteBlobs($remoteTrackingRef);

        foreach ($remoteBlobs as $commitSha => $remoteBlobSha) {
            if (!isset($localBlobs[$commitSha]) || $localBlobs[$commitSha] === $remoteBlobSha) {
                continue;
            }

            $remoteSnapshot = $this->readNote($commitSha, $remoteTrackingRef);
            $localSnapshot = $this->readNote($commitSha, $notesRef);

            if ($remoteSnapshot !== null && $localSnapshot !== null) {
                if ($remoteSnapshot->version <= QualitySnapshot::CURRENT_VERSION && $localSnapshot->version <= QualitySnapshot::CURRENT_VERSION) {
                    $this->writeSnapshot($remoteSnapshot->merge($localSnapshot), $commitSha, $notesRef, $fallbackAuthor);
                } elseif ($remoteSnapshot->version > QualitySnapshot::CURRENT_VERSION && $localSnapshot->version <= QualitySnapshot::CURRENT_VERSION) {
                    $this->writeSnapshot($remoteSnapshot, $commitSha, $notesRef, $fallbackAuthor);
                }
            } elseif ($remoteSnapshot !== null) {
                $this->writeSnapshot($remoteSnapshot, $commitSha, $notesRef, $fallbackAuthor);
            }
        }
    }

    private function throwSyncFailure(string $remote, Process $process, ?GitRemoteAuth $remoteAuth = null): never
    {
        $errorOutput = $this->redactSecret(
            trim($process->getErrorOutput() ?: $process->getOutput()),
            $remoteAuth,
        );
        $suffix = $errorOutput !== '' ? ' ' . $errorOutput : '';

        throw new RuntimeException(sprintf('Failed to synchronize quality notes from remote "%s".%s', $remote, $suffix));
    }

    public function recordNote(
        QualitySnapshot $snapshot,
        string $targetRef = 'HEAD',
        string $notesRef = self::DEFAULT_NOTES_REF,
        ?GitAuthor $fallbackAuthor = null,
    ): string {
        if ($snapshot->version < 1 || $snapshot->version > QualitySnapshot::CURRENT_VERSION) {
            throw new RuntimeException(sprintf('Cannot record quality note with unsupported schema version %d (supported: 1..%d).', $snapshot->version, QualitySnapshot::CURRENT_VERSION));
        }

        $commitSha = $this->resolveCommitSha($targetRef);

        $snapshotToWrite = $snapshot;
        $existing = $this->readNote($commitSha, $notesRef);
        if ($existing !== null) {
            $snapshotToWrite = $existing->merge($snapshot);
        }

        $this->writeSnapshot($snapshotToWrite, $commitSha, $notesRef, $fallbackAuthor);

        return $commitSha;
    }

    public function pushNotes(
        string $notesRef = self::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        int $maxAttempts = 3,
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $attempts = max(1, $maxAttempts);

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $this->fetchNotes($notesRef, $remote, $fallbackAuthor, $remoteAuth);

            $pushProcess = $this->createProcess([
                'git',
                'push',
                $remoteAuth->remoteUrl ?? $remote,
                $normalizedRef,
            ], $this->gitNetworkEnv($remoteAuth));
            $pushProcess->run();

            if ($pushProcess->isSuccessful()) {
                return;
            }

            $errorOutput = $this->redactSecret(
                trim($pushProcess->getErrorOutput() ?: $pushProcess->getOutput()),
                $remoteAuth,
            );
            $isConflict = str_contains($errorOutput, 'non-fast-forward')
                || str_contains($errorOutput, 'fetch first');

            if (!$isConflict || $attempt === $attempts) {
                throw new RuntimeException(sprintf('Failed to push git notes ref "%s" to "%s": %s', $normalizedRef, $remote, $errorOutput));
            }

            usleep(100_000 * $attempt);
        }
    }

    public function readNote(string $commitRef, string $notesRef = self::DEFAULT_NOTES_REF): ?QualitySnapshot
    {
        $process = $this->createProcess([
            'git',
            'notes',
            sprintf('--ref=%s', $notesRef),
            'show',
            $commitRef,
        ]);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $output = trim($process->getOutput());
        if ($output === '') {
            return null;
        }

        try {
            $snapshot = $this->serializer->deserializeSnapshot($output);

            return $snapshot->isEmpty() ? null : $snapshot;
        } catch (JsonException|InvalidArgumentException|SerializerExceptionInterface) {
            return null;
        }
    }

    public function resolveBaseline(
        string $baseRef = 'origin/main',
        BaselineResolutionStrategy $strategy = BaselineResolutionStrategy::MergeBase,
        string $notesRef = self::DEFAULT_NOTES_REF,
        int $maxWalkBack = self::DEFAULT_MAX_WALK_BACK,
        bool $firstParentOnly = false,
        ?MetricSection $requiredSection = null,
    ): ?ResolvedBaseline {
        $targetCommit = match ($strategy) {
            BaselineResolutionStrategy::MergeBase => $this->resolveMergeBase($baseRef, 'HEAD'),
            BaselineResolutionStrategy::Direct => $this->tryResolveCommitSha($baseRef),
        };

        if ($targetCommit === null) {
            return null;
        }

        $directNote = $this->readMatchingNote($targetCommit, $notesRef, $requiredSection);
        if ($directNote !== null) {
            return new ResolvedBaseline(
                commitSha: $targetCommit,
                snapshot: $directNote,
                commitsBehindTarget: 0,
            );
        }

        if ($maxWalkBack <= 0) {
            return null;
        }

        $revListCommand = [
            'git',
            'rev-list',
        ];

        if ($firstParentOnly) {
            $revListCommand[] = '--first-parent';
        }

        $revListCommand[] = $targetCommit;
        $revListCommand[] = '-n';
        $revListCommand[] = (string) ($maxWalkBack + 1);

        $revListProcess = $this->createProcess($revListCommand);
        $revListProcess->run();

        if (!$revListProcess->isSuccessful()) {
            return null;
        }

        $commits = array_values(array_filter(
            array_map('trim', explode("\n", $revListProcess->getOutput())),
            static fn (string $line): bool => $line !== '',
        ));

        foreach ($commits as $index => $sha) {
            if ($index === 0) {
                continue;
            }

            $note = $this->readMatchingNote($sha, $notesRef, $requiredSection);
            if ($note !== null) {
                return new ResolvedBaseline(
                    commitSha: $sha,
                    snapshot: $note,
                    commitsBehindTarget: $index,
                );
            }
        }

        return null;
    }

    /**
     * @return list<HistoryEntry>
     */
    public function getHistory(
        ?int $limit = 10,
        string $revisionRange = 'HEAD',
        string $notesRef = self::DEFAULT_NOTES_REF,
        bool $includeNotes = true,
    ): array {
        $command = [
            'git',
            'log',
            '--format=%H%x09%h%x09%cs%x09%P%x09%s',
        ];

        if ($limit !== null) {
            $command[] = '-n';
            $command[] = (string) max(1, $limit);
        }

        $command[] = '--end-of-options';
        $command[] = $revisionRange;
        $command[] = '--';

        $process = $this->createProcess($command);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to read git log for "%s": %s', $revisionRange, trim($process->getErrorOutput() ?: $process->getOutput())));
        }

        $lines = array_filter(
            explode("\n", trim($process->getOutput(), "\r\n")),
            static fn (string $line): bool => $line !== '',
        );

        $entries = [];
        foreach ($lines as $line) {
            $parts = explode("\t", $line, 5);
            if (count($parts) < 5) {
                continue;
            }

            [$fullSha, $shortSha, $date, $parents, $subject] = $parts;
            $firstParentSha = $parents !== '' ? explode(' ', $parents, 2)[0] : null;
            $entries[] = new HistoryEntry(
                commitSha: $fullSha,
                shortSha: $shortSha,
                subject: $subject,
                committedAt: $date,
                snapshot: $includeNotes ? $this->readNote($fullSha, $notesRef) : null,
                firstParentSha: $firstParentSha,
            );
        }

        return $entries;
    }

    public function getRepositoryRoot(): string
    {
        $process = $this->createProcess(['git', 'rev-parse', '--show-toplevel']);
        $process->run();

        if ($process->isSuccessful()) {
            return trim($process->getOutput());
        }

        return $this->workingDirectory ?? (getcwd() ?: '.');
    }

    public function addWorktree(string $worktreePath, string $commitRef): void
    {
        $process = $this->createProcess([
            'git',
            'worktree',
            'add',
            '--detach',
            $worktreePath,
            $commitRef,
        ]);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to create worktree for "%s": %s', $commitRef, trim($process->getErrorOutput() ?: $process->getOutput())));
        }
    }

    public function removeWorktree(string $worktreePath): void
    {
        $process = $this->createProcess([
            'git',
            'worktree',
            'remove',
            '--force',
            $worktreePath,
        ]);
        $process->run();

        if (is_dir($worktreePath)) {
            (new Process(['rm', '-rf', $worktreePath]))->run();
            $this->createProcess(['git', 'worktree', 'prune'])->run();
        }
    }

    public function resolveCommitSha(string $ref): string
    {
        $sha = $this->tryResolveCommitSha($ref);
        if ($sha === null) {
            throw new RuntimeException(sprintf('Could not resolve Git reference "%s".', $ref));
        }

        return $sha;
    }

    private function tryResolveCommitSha(string $ref): ?string
    {
        $process = $this->createProcess([
            'git',
            'rev-parse',
            '--verify',
            sprintf('%s^{commit}', $ref),
        ]);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        return trim($process->getOutput());
    }

    private function resolveMergeBase(string $baseRef, string $headRef): ?string
    {
        $process = $this->createProcess([
            'git',
            'merge-base',
            $baseRef,
            $headRef,
        ]);
        $process->run();

        if (!$process->isSuccessful()) {
            return $this->tryResolveCommitSha($baseRef);
        }

        return trim($process->getOutput());
    }

    private function writeSnapshot(
        QualitySnapshot $snapshot,
        string $commitSha,
        string $notesRef,
        ?GitAuthor $fallbackAuthor = null,
    ): void {
        $process = $this->createProcess([
            'git',
            ...$this->gitAuthorArgs($fallbackAuthor),
            'notes',
            sprintf('--ref=%s', $notesRef),
            'add',
            '-f',
            '-F',
            '-',
            $commitSha,
        ]);
        $process->setInput($this->serializer->serializeSnapshot($snapshot));
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to write git note on "%s": %s', $commitSha, trim($process->getErrorOutput() ?: $process->getOutput())));
        }
    }

    /**
     * @return list<string>
     */
    private function gitAuthorArgs(?GitAuthor $fallbackAuthor): array
    {
        if ($fallbackAuthor === null) {
            return [];
        }

        $args = [];

        if (!$this->hasGitConfig('user.name')) {
            $args[] = '-c';
            $args[] = sprintf('user.name=%s', $fallbackAuthor->name);
        }

        if (!$this->hasGitConfig('user.email')) {
            $args[] = '-c';
            $args[] = sprintf('user.email=%s', $fallbackAuthor->email);
        }

        return $args;
    }

    private function hasGitConfig(string $key): bool
    {
        $process = $this->createProcess(['git', 'config', '--get', $key]);
        $process->run();

        return $process->isSuccessful() && trim($process->getOutput()) !== '';
    }

    /**
     * @return array<string, string>
     */
    private function gitNetworkEnv(?GitRemoteAuth $remoteAuth): array
    {
        return ['GIT_TERMINAL_PROMPT' => '0'] + ($remoteAuth?->toGitEnv() ?? []);
    }

    private function redactSecret(string $text, ?GitRemoteAuth $remoteAuth): string
    {
        if ($remoteAuth === null) {
            return $text;
        }

        $redacted = str_replace($remoteAuth->authorizationHeader, '***', $text);
        if ($remoteAuth->secretToRedact === '') {
            return $redacted;
        }

        $redacted = str_replace($remoteAuth->secretToRedact, '***', $redacted);
        $encoded = rawurlencode($remoteAuth->secretToRedact);
        if ($encoded !== $remoteAuth->secretToRedact) {
            $redacted = str_replace($encoded, '***', $redacted);
        }

        return $redacted;
    }

    private function readMatchingNote(string $commitSha, string $notesRef, ?MetricSection $requiredSection): ?QualitySnapshot
    {
        $note = $this->readNote($commitSha, $notesRef);
        if ($note === null) {
            return null;
        }

        if ($requiredSection !== null && !$note->hasSection($requiredSection)) {
            return null;
        }

        return $note;
    }

    /**
     * @return array<string, string> Map of commit SHA => note blob SHA
     */
    private function listNoteBlobs(string $notesRef): array
    {
        $process = $this->createProcess([
            'git',
            'notes',
            sprintf('--ref=%s', $notesRef),
            'list',
        ]);
        $process->run();

        if (!$process->isSuccessful()) {
            return [];
        }

        $blobs = [];
        $lines = explode("\n", trim($process->getOutput(), "\r\n"));
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $parts = explode(' ', $trimmed, 2);
            if (count($parts) === 2) {
                $blobs[$parts[1]] = $parts[0];
            }
        }

        return $blobs;
    }

    private function normalizeNotesRef(string $notesRef): string
    {
        if (str_starts_with($notesRef, 'refs/')) {
            return $notesRef;
        }

        return sprintf('refs/notes/%s', ltrim($notesRef, '/'));
    }

    /**
     * @param list<string>           $command
     * @param ?array<string, string> $env
     */
    private function createProcess(array $command, ?array $env = null): Process
    {
        return new Process($command, $this->workingDirectory, $env);
    }
}
