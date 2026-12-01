<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitAuthor;

final readonly class CiContext
{
    public function __construct(
        public CiProvider $provider,
        public string $baseBranch,
        public bool $isDefaultBranchPush,
        public ?string $pullRequestId = null,
        public ?string $apiBaseUrl = null,
        public ?string $repositoryId = null,
        public ?string $commentToken = null,
        public ?string $gitPushToken = null,
        public ?string $gitProjectUrl = null,
        public ?string $stepSummaryPath = null,
        public ?string $runUrl = null,
        public ?GitAuthor $fallbackAuthor = null,
    ) {
    }

    public function buildAuthenticatedPushUrl(?string $existingRemoteUrl): ?string
    {
        if ($this->provider !== CiProvider::GitLab || $this->gitPushToken === null || $this->gitPushToken === '') {
            return null;
        }

        if ($existingRemoteUrl !== null) {
            if (!$this->isHttpUrl($existingRemoteUrl)) {
                return null;
            }

            return $this->injectGitLabToken($existingRemoteUrl, $this->gitPushToken);
        }

        if ($this->gitProjectUrl === null || !$this->isHttpUrl($this->gitProjectUrl)) {
            return null;
        }

        $projectUrl = rtrim($this->gitProjectUrl, '/');
        if (!str_ends_with($projectUrl, '.git')) {
            $projectUrl .= '.git';
        }

        return $this->injectGitLabToken($projectUrl, $this->gitPushToken);
    }

    private function isHttpUrl(string $url): bool
    {
        return str_starts_with(strtolower($url), 'http://')
            || str_starts_with(strtolower($url), 'https://');
    }

    private function injectGitLabToken(string $url, string $token): ?string
    {
        if (preg_match('#^(https?://)(?:[^/@]*@)?([^/@]+)(/.*)?$#i', $url, $matches) !== 1) {
            return null;
        }

        return sprintf(
            '%sgitlab-ci-token:%s@%s%s',
            $matches[1],
            rawurlencode($token),
            $matches[2],
            $matches[3] ?? '',
        );
    }
}
