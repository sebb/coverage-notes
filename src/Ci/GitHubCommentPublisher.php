<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;

final readonly class GitHubCommentPublisher implements CommentPublisherInterface
{
    private const int MAX_REPORT_BYTES = 60_000;
    private const int MAX_PAGES = 100;

    public function __construct(
        private HttpClientInterface $httpClient = new StreamHttpClient(),
        private CommentBodyFormatter $bodyFormatter = new CommentBodyFormatter(),
    ) {
    }

    public function publish(CiContext $context, string $markdownReport): CommentAction
    {
        if ($context->apiBaseUrl === null || $context->repositoryId === null || $context->pullRequestId === null) {
            throw new RuntimeException('Missing GitHub Actions context (GITHUB_REPOSITORY or pull request number) required to post a PR comment.');
        }

        if ($context->commentToken === null || $context->commentToken === '') {
            throw new RuntimeException('Missing GitHub token required to post or update pull request comments.');
        }

        $headers = [
            'Authorization' => 'Bearer ' . $context->commentToken,
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'quality-notes',
        ];

        $commentAuthor = $this->resolveCommentAuthor($context->apiBaseUrl, $headers);
        $existingCommentId = $this->findExistingCommentId(
            sprintf('%s/repos/%s/issues/%s/comments?per_page=100', $context->apiBaseUrl, $context->repositoryId, rawurlencode($context->pullRequestId)),
            $headers,
            $commentAuthor,
        );

        $truncationNotice = $context->runUrl !== null
            ? sprintf('_Report truncated due to GitHub comment size limits. See the [full Job Summary](%s)._', $context->runUrl)
            : '_Report truncated due to GitHub comment size limits._';
        $body = $this->bodyFormatter->format(
            self::MARKER,
            $markdownReport,
            self::MAX_REPORT_BYTES,
            $truncationNotice,
        );
        $payload = json_encode(['body' => $body], JSON_THROW_ON_ERROR);
        $writeHeaders = $headers + ['Content-Type' => 'application/json'];

        if ($existingCommentId !== null) {
            $updateUrl = sprintf('%s/repos/%s/issues/comments/%d', $context->apiBaseUrl, $context->repositoryId, $existingCommentId);
            $response = $this->httpClient->request('PATCH', $updateUrl, $writeHeaders, $payload);
            if (!$response->isSuccessful()) {
                throw new RuntimeException(sprintf('Failed to update PR quality comment #%d (HTTP %d).', $existingCommentId, $response->statusCode));
            }

            return CommentAction::Updated;
        }

        $createUrl = sprintf('%s/repos/%s/issues/%s/comments', $context->apiBaseUrl, $context->repositoryId, rawurlencode($context->pullRequestId));
        $response = $this->httpClient->request('POST', $createUrl, $writeHeaders, $payload);
        if (!$response->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to post PR quality comment on PR #%s (HTTP %d).', $context->pullRequestId, $response->statusCode));
        }

        return CommentAction::Created;
    }

    /**
     * @param array<string, string> $headers
     */
    private function resolveCommentAuthor(string $apiBaseUrl, array $headers): string
    {
        $response = $this->httpClient->request('GET', $apiBaseUrl . '/user', $headers);
        if (!$response->isSuccessful()) {
            return 'github-actions[bot]';
        }

        try {
            $decoded = $response->decodeJson('GitHub /user response');
        } catch (RuntimeException) {
            return 'github-actions[bot]';
        }

        $login = $decoded['login'] ?? null;

        return is_string($login) && $login !== '' ? $login : 'github-actions[bot]';
    }

    /**
     * @param array<string, string> $headers
     */
    private function findExistingCommentId(string $initialUrl, array $headers, string $commentAuthor): ?int
    {
        $markerPrefix = self::MARKER . "\n";
        $nextUrl = $initialUrl;

        for ($page = 1; $page <= self::MAX_PAGES && $nextUrl !== null; ++$page) {
            $response = $this->httpClient->request('GET', $nextUrl, $headers);
            if (!$response->isSuccessful()) {
                throw new RuntimeException(sprintf('Failed to list comments on PR (HTTP %d).', $response->statusCode));
            }

            $comments = $response->decodeJson('GitHub PR comments response');
            foreach ($comments as $comment) {
                $matchedId = $this->extractMatchingCommentId($comment, $commentAuthor, $markerPrefix);
                if ($matchedId !== null) {
                    return $matchedId;
                }
            }

            $nextUrl = $this->extractNextLink($response->getHeader('link'));
        }

        return null;
    }

    private function extractMatchingCommentId(mixed $comment, string $commentAuthor, string $markerPrefix): ?int
    {
        if (!is_array($comment)) {
            return null;
        }

        $body = $comment['body'] ?? null;
        $user = $comment['user'] ?? null;
        $userLogin = is_array($user) ? ($user['login'] ?? null) : null;
        $userType = is_array($user) ? ($user['type'] ?? null) : null;
        $commentId = $comment['id'] ?? null;

        $isAuthorizedAuthor = $userLogin === $commentAuthor || $userType === 'Bot';
        if ($isAuthorizedAuthor && is_string($body) && str_starts_with($body, $markerPrefix) && is_int($commentId)) {
            return $commentId;
        }

        return null;
    }

    private function extractNextLink(?string $linkHeader): ?string
    {
        if ($linkHeader === null || $linkHeader === '') {
            return null;
        }

        if (preg_match('/<([^>]+)>;\s*rel="next"/', $linkHeader, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
