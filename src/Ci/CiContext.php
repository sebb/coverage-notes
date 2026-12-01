<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitAuthor;
use Sebb\QualityNotes\Git\GitRemoteAuth;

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

    public function buildGitRemoteAuth(?string $existingRemoteUrl): ?GitRemoteAuth
    {
        if ($this->provider !== CiProvider::GitLab || $this->gitPushToken === null || $this->gitPushToken === '') {
            return null;
        }

        $targetUrl = $existingRemoteUrl;
        if ($targetUrl === null) {
            if ($this->gitProjectUrl === null) {
                return null;
            }

            $projectUrl = rtrim($this->gitProjectUrl, '/');
            $targetUrl = str_ends_with($projectUrl, '.git') ? $projectUrl : $projectUrl . '.git';
        }

        if (!str_starts_with(strtolower($targetUrl), 'https://')) {
            return null;
        }

        $cleanUrl = $this->stripHttpsUserInfo($targetUrl);
        if ($cleanUrl === null) {
            return null;
        }

        return new GitRemoteAuth(
            remoteUrl: $cleanUrl,
            authorizationHeader: 'Basic ' . base64_encode('gitlab-ci-token:' . $this->gitPushToken),
            secretToRedact: $this->gitPushToken,
        );
    }

    private function stripHttpsUserInfo(string $url): ?string
    {
        if (preg_match('#^(https://)(?:[^/@]*@)?([^/@]+)(/.*)?$#i', $url, $matches) !== 1) {
            return null;
        }

        return sprintf('%s%s%s', $matches[1], $matches[2], $matches[3] ?? '');
    }
}
