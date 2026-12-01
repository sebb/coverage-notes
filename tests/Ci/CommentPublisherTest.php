<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Ci;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentBodyFormatter;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Ci\GitHubCommentPublisher;
use Sebb\QualityNotes\Ci\GitLabCommentPublisher;
use Sebb\QualityNotes\Ci\HttpClientInterface;
use Sebb\QualityNotes\Ci\HttpResponse;

final class CommentPublisherTest extends TestCase
{
    public function testHttpResponseHelpersAndJsonDecoding(): void
    {
        $response = new HttpResponse(201, ['content-type' => ['application/json']], '{"id":5}');

        self::assertTrue($response->isSuccessful());
        self::assertSame('application/json', $response->getHeader('Content-Type'));
        self::assertNull($response->getHeader('X-Missing'));
        self::assertSame(['id' => 5], $response->decodeJson('test'));

        $emptyHeader = new HttpResponse(404, ['x-empty' => []], 'not json');
        self::assertFalse($emptyHeader->isSuccessful());
        self::assertNull($emptyHeader->getHeader('x-empty'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON in test');
        $emptyHeader->decodeJson('test');
    }

    public function testHttpResponseThrowsWhenDecodedJsonIsScalar(): void
    {
        $response = new HttpResponse(200, [], '"hello"');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected JSON object or array in scalar test.');
        $response->decodeJson('scalar test');
    }

    public function testCommentBodyFormatterTruncatesAtLineBoundary(): void
    {
        $formatter = new CommentBodyFormatter();

        $formatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            "line one\nline two\nline three",
            18,
            '_Truncated._',
        );

        self::assertSame("<!-- quality-notes-report -->\nline one\nline two\n_Truncated._\n", $formatted);
    }

    public function testGitLabPublisherCreatesNoteAfterPaginatingEmptyResult(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(200, ['x-next-page' => ['']], json_encode([
                'not-an-array',
                ['id' => 10, 'author' => ['id' => 11], 'body' => CommentPublisherInterface::MARKER . "\nspoof"],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(201, [], '{"id":12}'),
        ], $calls);

        $publisher = new GitLabCommentPublisher($http);
        $action = $publisher->publish($this->gitLabContext(), "### Report\n");

        self::assertSame(CommentAction::Created, $action);
        self::assertCount(3, $calls);
        $this->assertCall($calls, 0, 'GET', 'https://gitlab.example.com/api/v4/user');
        $this->assertCall($calls, 1, 'GET', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes?per_page=100&sort=asc&page=1');
        $this->assertCall($calls, 2, 'POST', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes', CommentPublisherInterface::MARKER . "\n### Report\n");
    }

    public function testGitLabPublisherUpdatesMatchingNoteAcrossPagesAndTruncatesLargeReports(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(200, ['x-next-page' => ['2']], json_encode([
                ['id' => 10, 'author' => ['id' => 123], 'body' => CommentPublisherInterface::MARKER . "\nspoof"],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(200, ['x-next-page' => ['']], json_encode([
                ['id' => 55, 'author' => ['id' => 99], 'body' => CommentPublisherInterface::MARKER . "\nold report"],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(200, [], '{"id":55}'),
        ], $calls);

        $publisher = new GitLabCommentPublisher($http);
        $largeReport = str_repeat("line\n", 200_000);
        $action = $publisher->publish($this->gitLabContext(), $largeReport);

        self::assertSame(CommentAction::Updated, $action);
        $this->assertCall(
            $calls,
            3,
            'PUT',
            'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes/55',
            'Report truncated due to GitLab comment size limits. See the [full CI job](https://gitlab.example.com/job/1).',
        );

        $noRunUrlCalls = $this->newCallLog();
        $noRunUrlHttp = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(200, ['x-next-page' => ['']], '[]'),
            new HttpResponse(201, [], '{"id":56}'),
        ], $noRunUrlCalls);
        self::assertSame(
            CommentAction::Created,
            (new GitLabCommentPublisher($noRunUrlHttp))->publish($this->gitLabContext(runUrl: null), $largeReport),
        );
        $this->assertCall(
            $noRunUrlCalls,
            2,
            'POST',
            'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes',
            '_Report truncated due to GitLab comment size limits._',
        );
    }

    public function testGitLabPublisherValidatesMissingContextAndToken(): void
    {
        $publisher = new GitLabCommentPublisher();

        try {
            $publisher->publish(new CiContext(CiProvider::GitLab, 'main', false), 'body');
            self::fail('Expected missing GitLab context exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitLab CI context', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing GITLAB_TOKEN');
        $publisher->publish(new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '7',
            apiBaseUrl: 'https://gitlab.example.com/api/v4',
            repositoryId: '42',
            commentToken: null,
        ), 'body');
    }

    public function testGitLabPublisherThrowsOnApiFailures(): void
    {
        $calls = $this->newCallLog();
        $httpUserFail = $this->createFakeHttpClient([new HttpResponse(401, [], '{}')], $calls);

        try {
            (new GitLabCommentPublisher($httpUserFail))->publish($this->gitLabContext(), 'report');
            self::fail('Expected /user HTTP failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to resolve GitLab token user (HTTP 401)', $e->getMessage());
        }

        $httpBadUserId = $this->createFakeHttpClient([new HttpResponse(200, [], '{"id":"bad"}')], $calls);
        try {
            (new GitLabCommentPublisher($httpBadUserId))->publish($this->gitLabContext(), 'report');
            self::fail('Expected invalid user id exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('did not include an integer user id', $e->getMessage());
        }

        $httpListFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(500, [], '{}'),
        ], $calls);
        try {
            (new GitLabCommentPublisher($httpListFail))->publish($this->gitLabContext(), 'report');
            self::fail('Expected list failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to list GitLab MR notes on page 1 (HTTP 500)', $e->getMessage());
        }

        $httpPostFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(200, [], '[]'),
            new HttpResponse(403, [], '{}'),
        ], $calls);
        try {
            (new GitLabCommentPublisher($httpPostFail))->publish($this->gitLabContext(), 'report');
            self::fail('Expected POST failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to create GitLab MR note (HTTP 403)', $e->getMessage());
        }

        $httpMaxPages = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            ...array_fill(0, 100, new HttpResponse(200, ['x-next-page' => ['2']], '[{}]')),
            new HttpResponse(201, [], '{"id":100}'),
        ], $calls);
        self::assertSame(
            CommentAction::Created,
            (new GitLabCommentPublisher($httpMaxPages))->publish($this->gitLabContext(), 'report'),
        );

        $httpPutFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"id":99}'),
            new HttpResponse(200, ['x-next-page' => ['']], json_encode([
                ['id' => 55, 'author' => ['id' => 99], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(502, [], '{}'),
        ], $calls);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to update GitLab MR note #55 (HTTP 502)');
        (new GitLabCommentPublisher($httpPutFail))->publish($this->gitLabContext(), 'report');
    }

    public function testGitHubPublisherUpdatesStickyCommentAcrossPaginationAndTruncatesLargeBody(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeHttpClient([
            new HttpResponse(403, [], '{"message":"Resource not accessible by integration"}'),
            new HttpResponse(
                200,
                ['link' => ['<https://api.github.com/repos/sebb/quality-notes/issues/5/comments?per_page=100&page=2>; rel="next"']],
                json_encode([
                    ['id' => 1, 'user' => ['login' => 'human', 'type' => 'User'], 'body' => CommentPublisherInterface::MARKER . "\nspoof"],
                ], JSON_THROW_ON_ERROR),
            ),
            new HttpResponse(
                200,
                [],
                json_encode([
                    ['id' => 888, 'user' => ['login' => 'github-actions[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
                ], JSON_THROW_ON_ERROR),
            ),
            new HttpResponse(200, [], '{"id":888}'),
        ], $calls);

        $publisher = new GitHubCommentPublisher($http);
        $largeReport = str_repeat("row\n", 20_000);
        $action = $publisher->publish($this->gitHubContext(), $largeReport);

        self::assertSame(CommentAction::Updated, $action);
        $this->assertCall(
            $calls,
            3,
            'PATCH',
            'https://api.github.com/repos/sebb/quality-notes/issues/comments/888',
            'Report truncated due to GitHub comment size limits. See the [full Job Summary](https://github.com/sebb/quality-notes/actions/runs/10).',
        );

        $noRunUrlCalls = $this->newCallLog();
        $noRunUrlHttp = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"login":"github-actions[bot]"}'),
            new HttpResponse(200, [], '[]'),
            new HttpResponse(201, [], '{"id":889}'),
        ], $noRunUrlCalls);
        self::assertSame(
            CommentAction::Created,
            (new GitHubCommentPublisher($noRunUrlHttp))->publish($this->gitHubContext(runUrl: null), $largeReport),
        );
        $this->assertCall(
            $noRunUrlCalls,
            2,
            'POST',
            'https://api.github.com/repos/sebb/quality-notes/issues/5/comments',
            '_Report truncated due to GitHub comment size limits._',
        );
    }

    public function testGitHubPublisherCreatesCommentAndValidatesErrors(): void
    {
        $calls = $this->newCallLog();
        $httpCreate = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"login":"quality-bot"}'),
            new HttpResponse(200, ['link' => ['<https://api.github.com/next>; rel="prev"']], json_encode([
                'ignored-non-array',
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(201, [], '{"id":900}'),
        ], $calls);

        $action = (new GitHubCommentPublisher($httpCreate))->publish($this->gitHubContext(), "### Summary\n");
        self::assertSame(CommentAction::Created, $action);
        $this->assertCall($calls, 2, 'POST', 'https://api.github.com/repos/sebb/quality-notes/issues/5/comments');

        try {
            (new GitHubCommentPublisher())->publish(new CiContext(CiProvider::GitHub, 'main', false), 'body');
            self::fail('Expected missing GitHub context exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitHub Actions context', $e->getMessage());
        }

        try {
            (new GitHubCommentPublisher())->publish(new CiContext(
                provider: CiProvider::GitHub,
                baseBranch: 'main',
                isDefaultBranchPush: false,
                pullRequestId: '5',
                apiBaseUrl: 'https://api.github.com',
                repositoryId: 'sebb/quality-notes',
                commentToken: null,
            ), 'body');
            self::fail('Expected missing GitHub token exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitHub token', $e->getMessage());
        }

        $httpListFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], 'not-json'),
            new HttpResponse(500, [], '{}'),
        ], $calls);
        try {
            (new GitHubCommentPublisher($httpListFail))->publish($this->gitHubContext(), 'body');
            self::fail('Expected list failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to list comments on PR (HTTP 500)', $e->getMessage());
        }

        $httpPatchFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"login":"quality-bot"}'),
            new HttpResponse(200, [], json_encode([
                ['id' => 12, 'user' => ['login' => 'quality-bot', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR)),
            new HttpResponse(422, [], '{}'),
        ], $calls);
        try {
            (new GitHubCommentPublisher($httpPatchFail))->publish($this->gitHubContext(), 'body');
            self::fail('Expected PATCH failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to update PR quality comment #12 (HTTP 422)', $e->getMessage());
        }

        $httpPostFail = $this->createFakeHttpClient([
            new HttpResponse(200, [], '{"login":"quality-bot"}'),
            new HttpResponse(200, [], '[]'),
            new HttpResponse(403, [], '{}'),
        ], $calls);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to post PR quality comment on PR #5 (HTTP 403)');
        (new GitHubCommentPublisher($httpPostFail))->publish($this->gitHubContext(), 'body');
    }

    private function gitLabContext(?string $runUrl = 'https://gitlab.example.com/job/1'): CiContext
    {
        return new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '7',
            apiBaseUrl: 'https://gitlab.example.com/api/v4',
            repositoryId: '42',
            commentToken: 'glpat-secret',
            runUrl: $runUrl,
        );
    }

    private function gitHubContext(?string $runUrl = 'https://github.com/sebb/quality-notes/actions/runs/10'): CiContext
    {
        return new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '5',
            apiBaseUrl: 'https://api.github.com',
            repositoryId: 'sebb/quality-notes',
            commentToken: 'ghp-secret',
            runUrl: $runUrl,
        );
    }

    /**
     * @param ArrayObject<int, array{method: string, url: string, headers: array<string, string>, body: ?string}> $calls
     */
    private function assertCall(ArrayObject $calls, int $index, string $method, string $url, ?string $bodyContains = null): void
    {
        $call = $calls[$index] ?? null;
        self::assertIsArray($call);
        self::assertSame($method, $call['method']);
        self::assertSame($url, $call['url']);

        if ($bodyContains !== null) {
            $rawBody = $call['body'] ?? '';
            $decoded = json_decode($rawBody, true);
            $textToCheck = is_array($decoded) && is_string($decoded['body'] ?? null) ? $decoded['body'] : $rawBody;
            self::assertStringContainsString($bodyContains, $textToCheck);
        }
    }

    /**
     * @return ArrayObject<int, array{method: string, url: string, headers: array<string, string>, body: ?string}>
     */
    private function newCallLog(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * @param list<HttpResponse>                                                                                  $responses
     * @param ArrayObject<int, array{method: string, url: string, headers: array<string, string>, body: ?string}> $calls
     */
    private function createFakeHttpClient(array $responses, ArrayObject $calls): HttpClientInterface
    {
        return new class($responses, $calls) implements HttpClientInterface {
            private int $index = 0;

            /**
             * @param list<HttpResponse>                                                                                  $responses
             * @param ArrayObject<int, array{method: string, url: string, headers: array<string, string>, body: ?string}> $calls
             */
            public function __construct(
                private readonly array $responses,
                private readonly ArrayObject $calls,
            ) {
            }

            public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
            {
                $this->calls[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                ];

                $response = $this->responses[$this->index] ?? new HttpResponse(500, [], 'No fake response configured.');
                ++$this->index;

                return $response;
            }
        };
    }
}
