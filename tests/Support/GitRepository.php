<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class GitRepository
{
    public function __construct(
        public string $rootDir,
        public string $repoDir,
        public ?string $remoteDir = null,
    ) {
    }

    public static function create(string $prefix = 'quality-notes-test', bool $withRemote = false): self
    {
        $rootDir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
        $repoDir = $rootDir . '/repo';
        $remoteDir = $withRemote ? $rootDir . '/remote.git' : null;

        mkdir($repoDir, 0777, true);
        if ($remoteDir !== null) {
            mkdir($remoteDir, 0777, true);
        }

        $repo = new self($rootDir, $repoDir, $remoteDir);

        if ($remoteDir !== null) {
            $repo->runGit(['init', '--bare'], $remoteDir);
        }

        $repo->runGit(['init', '-b', 'main']);
        $repo->runGit(['config', 'user.name', 'Test User']);
        $repo->runGit(['config', 'user.email', 'test@example.com']);

        if ($remoteDir !== null) {
            $repo->runGit(['remote', 'add', 'origin', $remoteDir]);
        }

        return $repo;
    }

    /**
     * @param list<string>           $args
     * @param ?array<string, string> $env
     */
    public function runGit(array $args, ?string $cwd = null, ?array $env = null): string
    {
        $process = new Process(['git', ...$args], $cwd ?? $this->repoDir, $env);
        $process->mustRun();

        return trim($process->getOutput());
    }

    public function createClone(string $name, ?string $userName = null, ?string $userEmail = null): string
    {
        if ($this->remoteDir === null) {
            throw new RuntimeException('Cannot clone repository without a remote.');
        }

        $cloneDir = $this->rootDir . '/' . $name;
        $this->runGit(['clone', $this->remoteDir, $cloneDir], $this->rootDir);
        $this->runGit(['config', 'user.name', $userName ?? 'Clone User'], $cloneDir);
        $this->runGit(['config', 'user.email', $userEmail ?? 'clone@example.com'], $cloneDir);

        return $cloneDir;
    }

    public function cleanup(): void
    {
        if (is_dir($this->rootDir)) {
            (new Process(['rm', '-rf', $this->rootDir]))->run();
        }
    }
}
