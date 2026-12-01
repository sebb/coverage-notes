<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitAuthor;

final readonly class CiContextResolver
{
    /**
     * @param ?array<string, mixed> $env
     */
    public function resolve(
        CiProvider $requestedProvider = CiProvider::Auto,
        ?string $baseBranchOverride = null,
        ?array $env = null,
        string $remote = 'origin',
    ): CiContext {
        $effectiveEnv = $env ?? getenv();
        $normalizedOverride = $this->normalizeBaseBranch($baseBranchOverride, $remote);
        $provider = $this->detectProvider($requestedProvider, $effectiveEnv);

        return match ($provider) {
            CiProvider::GitLab => $this->resolveGitLab($effectiveEnv, $normalizedOverride),
            CiProvider::GitHub => $this->resolveGitHub($effectiveEnv, $normalizedOverride),
            CiProvider::Generic, CiProvider::Auto => new CiContext(
                provider: CiProvider::Generic,
                baseBranch: $normalizedOverride ?? 'main',
                isDefaultBranchPush: false,
            ),
        };
    }

    /**
     * @param array<string, mixed> $env
     */
    private function detectProvider(CiProvider $requestedProvider, array $env): CiProvider
    {
        if ($requestedProvider !== CiProvider::Auto) {
            return $requestedProvider;
        }

        if (strtolower($this->readEnv($env, 'GITLAB_CI') ?? '') === 'true') {
            return CiProvider::GitLab;
        }

        if (strtolower($this->readEnv($env, 'GITHUB_ACTIONS') ?? '') === 'true') {
            return CiProvider::GitHub;
        }

        return CiProvider::Generic;
    }

    /**
     * @param array<string, mixed> $env
     */
    private function resolveGitLab(array $env, ?string $baseBranchOverride): CiContext
    {
        $defaultBranch = $this->readEnv($env, 'CI_DEFAULT_BRANCH') ?? 'main';
        $mrTargetBranch = $this->readEnv($env, 'CI_MERGE_REQUEST_TARGET_BRANCH_NAME');
        $mrIid = $this->readEnv($env, 'CI_MERGE_REQUEST_IID');
        $commitBranch = $this->readEnv($env, 'CI_COMMIT_BRANCH');

        $baseBranch = $baseBranchOverride ?? $mrTargetBranch ?? $defaultBranch;
        $recordBranch = $baseBranchOverride ?? $defaultBranch;
        $isDefaultBranchPush = $mrIid === null && $commitBranch !== null && $commitBranch === $recordBranch;

        $commentToken = $this->readEnv($env, 'GITLAB_TOKEN');
        $gitPushToken = $commentToken ?? $this->readEnv($env, 'CI_JOB_TOKEN');

        $apiBaseUrl = $this->readEnv($env, 'CI_API_V4_URL');
        if ($apiBaseUrl !== null) {
            $apiBaseUrl = rtrim($apiBaseUrl, '/');
        }

        $serverHost = $this->readEnv($env, 'CI_SERVER_HOST') ?? 'gitlab.com';
        $projectPath = $this->readEnv($env, 'CI_PROJECT_PATH');
        $gitProjectUrl = $this->readEnv($env, 'CI_PROJECT_URL')
            ?? ($projectPath !== null ? sprintf('https://%s/%s', $serverHost, ltrim($projectPath, '/')) : null);

        return new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: $baseBranch,
            isDefaultBranchPush: $isDefaultBranchPush,
            pullRequestId: $mrIid,
            apiBaseUrl: $apiBaseUrl,
            repositoryId: $this->readEnv($env, 'CI_PROJECT_ID'),
            commentToken: $commentToken,
            gitPushToken: $gitPushToken,
            gitProjectUrl: $gitProjectUrl,
            stepSummaryPath: null,
            runUrl: $this->readEnv($env, 'CI_JOB_URL'),
            fallbackAuthor: new GitAuthor('gitlab-ci', sprintf('gitlab-ci@users.noreply.%s', $serverHost)),
        );
    }

    /**
     * @param array<string, mixed> $env
     */
    private function resolveGitHub(array $env, ?string $baseBranchOverride): CiContext
    {
        $baseBranch = $baseBranchOverride ?? $this->readEnv($env, 'GITHUB_BASE_REF') ?? 'main';
        $recordBranch = $baseBranchOverride ?? 'main';
        $eventName = $this->readEnv($env, 'GITHUB_EVENT_NAME');
        $refName = $this->readEnv($env, 'GITHUB_REF_NAME');
        $isDefaultBranchPush = $eventName === 'push' && $refName === $recordBranch;

        $repository = $this->readEnv($env, 'GITHUB_REPOSITORY');
        $serverUrl = rtrim($this->readEnv($env, 'GITHUB_SERVER_URL') ?? 'https://github.com', '/');
        $runId = $this->readEnv($env, 'GITHUB_RUN_ID');
        $runUrl = ($repository !== null && $runId !== null)
            ? sprintf('%s/%s/actions/runs/%s', $serverUrl, $repository, $runId)
            : null;

        return new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: $baseBranch,
            isDefaultBranchPush: $isDefaultBranchPush,
            pullRequestId: $this->resolveGitHubPullRequestId($env),
            apiBaseUrl: rtrim($this->readEnv($env, 'GITHUB_API_URL') ?? 'https://api.github.com', '/'),
            repositoryId: $repository,
            commentToken: $this->readEnv($env, 'GH_TOKEN') ?? $this->readEnv($env, 'GITHUB_TOKEN'),
            gitPushToken: null,
            gitProjectUrl: null,
            stepSummaryPath: $this->readEnv($env, 'GITHUB_STEP_SUMMARY'),
            runUrl: $runUrl,
            fallbackAuthor: new GitAuthor('github-actions[bot]', '41898282+github-actions[bot]@users.noreply.github.com'),
        );
    }

    /**
     * @param array<string, mixed> $env
     */
    private function resolveGitHubPullRequestId(array $env): ?string
    {
        $prNumber = $this->readEnv($env, 'GITHUB_PR_NUMBER');
        if ($prNumber !== null && preg_match('/^\d+$/', $prNumber) === 1) {
            return $prNumber;
        }

        $eventPath = $this->readEnv($env, 'GITHUB_EVENT_PATH');
        if ($eventPath !== null) {
            $fromEvent = $this->extractPullRequestNumberFromEventFile($eventPath);
            if ($fromEvent !== null) {
                return $fromEvent;
            }
        }

        $githubRef = $this->readEnv($env, 'GITHUB_REF');
        if ($githubRef !== null && preg_match('#^refs/pull/(\d+)/#', $githubRef, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function extractPullRequestNumberFromEventFile(string $eventPath): ?string
    {
        if (!is_file($eventPath)) {
            return null;
        }

        $raw = file_get_contents($eventPath);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['pull_request']) || !is_array($decoded['pull_request'])) {
            return null;
        }

        $number = $decoded['pull_request']['number'] ?? null;
        if (is_int($number) || (is_string($number) && preg_match('/^\d+$/', $number) === 1)) {
            return (string) $number;
        }

        return null;
    }

    private function normalizeBaseBranch(?string $baseBranchOverride, string $remote): ?string
    {
        if ($baseBranchOverride === null) {
            return null;
        }

        $trimmed = trim($baseBranchOverride);
        if ($trimmed === '') {
            return null;
        }

        $remotePrefix = $remote . '/';
        if (str_starts_with($trimmed, $remotePrefix)) {
            $stripped = substr($trimmed, strlen($remotePrefix));

            return $stripped !== '' ? $stripped : null;
        }

        return $trimmed;
    }

    /**
     * @param array<string, mixed> $env
     */
    private function readEnv(array $env, string $key): ?string
    {
        $value = $env[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
