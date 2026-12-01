<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

final readonly class GitRemoteAuth
{
    public function __construct(
        public string $remoteUrl,
        public string $authorizationHeader,
        public string $secretToRedact,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toGitEnv(): array
    {
        return [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => sprintf('http.%s.extraHeader', $this->remoteUrl),
            'GIT_CONFIG_VALUE_0' => 'Authorization: ' . $this->authorizationHeader,
        ];
    }
}
