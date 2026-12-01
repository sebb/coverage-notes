<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: CiProvider::GitLab->value)]
final readonly class GitLabCommentPublisher implements CommentPublisherInterface
{
    private const int MAX_REPORT_BYTES = 900_000;
    private const int MAX_PAGES = 100;
    private const int PER_PAGE = 100;

    public function __construct(
        private CiHttpClient $httpClient,
        private CommentBodyFormatter $bodyFormatter,
    ) {
    }

    public function publish(CiContext $context, string $markdownReport): CommentAction
    {
        if ($context->apiBaseUrl === null || $context->repositoryId === null || $context->pullRequestId === null) {
            throw new RuntimeException('Missing GitLab CI context (CI_API_V4_URL, CI_PROJECT_ID, or CI_MERGE_REQUEST_IID) required to post an MR comment.');
        }

        if ($context->commentToken === null || $context->commentToken === '') {
            throw new RuntimeException('Missing GITLAB_TOKEN with api scope required to post or update Merge Request comments.');
        }

        $headers = [
            'PRIVATE-TOKEN' => $context->commentToken,
            'Accept' => 'application/json',
        ];

        $botUserId = $this->resolveCurrentUserId($context->apiBaseUrl, $headers);
        $notesUrl = sprintf(
            '%s/projects/%s/merge_requests/%s/notes',
            $context->apiBaseUrl,
            rawurlencode($context->repositoryId),
            rawurlencode($context->pullRequestId),
        );

        $existingNoteId = $this->findExistingNoteId($notesUrl, $headers, $botUserId);
        $truncationNotice = $context->runUrl !== null
            ? sprintf('_Report truncated due to GitLab comment size limits. See the [full CI job](%s)._', $context->runUrl)
            : '_Report truncated due to GitLab comment size limits._';
        $body = $this->bodyFormatter->format(
            self::MARKER,
            $markdownReport,
            self::MAX_REPORT_BYTES,
            $truncationNotice,
        );
        $payload = json_encode(['body' => $body], JSON_THROW_ON_ERROR);

        $writeHeaders = $headers + ['Content-Type' => 'application/json'];

        if ($existingNoteId !== null) {
            $response = $this->httpClient->request('PUT', sprintf('%s/%d', $notesUrl, $existingNoteId), $writeHeaders, $payload);
            if (!$response->isSuccessful()) {
                throw new RuntimeException(sprintf('Failed to update GitLab MR note #%d (HTTP %d).', $existingNoteId, $response->statusCode));
            }

            return CommentAction::Updated;
        }

        $response = $this->httpClient->request('POST', $notesUrl, $writeHeaders, $payload);
        if (!$response->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to create GitLab MR note (HTTP %d).', $response->statusCode));
        }

        return CommentAction::Created;
    }

    /**
     * @param array<string, string> $headers
     */
    private function resolveCurrentUserId(string $apiBaseUrl, array $headers): int
    {
        $response = $this->httpClient->request('GET', $apiBaseUrl . '/user', $headers);
        if (!$response->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to resolve GitLab token user (HTTP %d).', $response->statusCode));
        }

        $decoded = $response->decodeJson('GitLab /user response');
        $userId = $decoded['id'] ?? null;
        if (!is_int($userId)) {
            throw new RuntimeException('GitLab /user response did not include an integer user id.');
        }

        return $userId;
    }

    /**
     * @param array<string, string> $headers
     */
    private function findExistingNoteId(string $notesUrl, array $headers, int $botUserId): ?int
    {
        $markerPrefix = self::MARKER . "\n";

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $pageUrl = sprintf('%s?per_page=%d&sort=asc&page=%d', $notesUrl, self::PER_PAGE, $page);
            $response = $this->httpClient->request('GET', $pageUrl, $headers);
            if (!$response->isSuccessful()) {
                throw new RuntimeException(sprintf('Failed to list GitLab MR notes on page %d (HTTP %d).', $page, $response->statusCode));
            }

            $notes = $response->decodeJson('GitLab MR notes response');
            if ($notes === []) {
                return null;
            }

            foreach ($notes as $note) {
                $matchedId = $this->extractMatchingNoteId($note, $botUserId, $markerPrefix);
                if ($matchedId !== null) {
                    return $matchedId;
                }
            }

            $nextPage = $response->getHeader('x-next-page');
            if ($nextPage === null || trim($nextPage) === '' || count($notes) < self::PER_PAGE) {
                return null;
            }
        }

        return null;
    }

    private function extractMatchingNoteId(mixed $note, int $botUserId, string $markerPrefix): ?int
    {
        if (!is_array($note)) {
            return null;
        }

        $author = $note['author'] ?? null;
        $authorId = is_array($author) ? ($author['id'] ?? null) : null;
        $body = $note['body'] ?? null;
        $noteId = $note['id'] ?? null;

        if ($authorId === $botUserId && is_string($body) && str_starts_with($body, $markerPrefix) && is_int($noteId)) {
            return $noteId;
        }

        return null;
    }
}
