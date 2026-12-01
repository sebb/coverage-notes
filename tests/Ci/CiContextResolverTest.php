<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Ci;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiContextResolver;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Git\GitAuthor;

final class CiContextResolverTest extends TestCase
{
    public function testResolvesGenericContextWhenNoCiProviderIsDetected(): void
    {
        $resolver = new CiContextResolver();

        $context = $resolver->resolve(env: []);

        self::assertSame(CiProvider::Generic, $context->provider);
        self::assertSame('main', $context->baseBranch);
        self::assertFalse($context->isDefaultBranchPush);
        self::assertNull($context->pullRequestId);
        self::assertNull($context->commentToken);
        self::assertNull($context->gitPushToken);
        self::assertNull($context->fallbackAuthor);
    }

    public function testStripsRemotePrefixFromBaseBranchOverride(): void
    {
        $resolver = new CiContextResolver();

        $context = $resolver->resolve(baseBranchOverride: 'origin/develop', env: []);

        self::assertSame('develop', $context->baseBranch);

        $upstreamContext = $resolver->resolve(baseBranchOverride: 'upstream/release', env: [], remote: 'upstream');
        self::assertSame('release', $upstreamContext->baseBranch);

        $blankContext = $resolver->resolve(baseBranchOverride: '   ', env: []);
        self::assertSame('main', $blankContext->baseBranch);

        $trailingSlashContext = $resolver->resolve(baseBranchOverride: 'origin/', env: []);
        self::assertSame('main', $trailingSlashContext->baseBranch);
    }

    public function testResolvesGitLabMergeRequestContext(): void
    {
        $resolver = new CiContextResolver();

        $context = $resolver->resolve(env: [
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
            'CI_MERGE_REQUEST_IID' => '42',
            'CI_COMMIT_BRANCH' => 'feat/login',
            'CI_API_V4_URL' => 'https://gitlab.example.com/api/v4/',
            'CI_PROJECT_ID' => '123',
            'CI_SERVER_HOST' => 'gitlab.example.com',
            'CI_PROJECT_PATH' => 'group/project',
            'CI_JOB_TOKEN' => 'job-token-xyz',
            'CI_JOB_URL' => 'https://gitlab.example.com/group/project/-/jobs/99',
        ]);

        self::assertSame(CiProvider::GitLab, $context->provider);
        self::assertSame('develop', $context->baseBranch);
        self::assertFalse($context->isDefaultBranchPush);
        self::assertSame('42', $context->pullRequestId);
        self::assertSame('https://gitlab.example.com/api/v4', $context->apiBaseUrl);
        self::assertSame('123', $context->repositoryId);
        self::assertNull($context->commentToken);
        self::assertSame('job-token-xyz', $context->gitPushToken);
        self::assertSame('https://gitlab.example.com/group/project', $context->gitProjectUrl);
        self::assertSame('https://gitlab.example.com/group/project/-/jobs/99', $context->runUrl);
        self::assertEquals(new GitAuthor('gitlab-ci', 'gitlab-ci@users.noreply.gitlab.example.com'), $context->fallbackAuthor);
    }

    public function testResolvesGitLabDefaultBranchPushContextWithGitLabToken(): void
    {
        $resolver = new CiContextResolver();

        $context = $resolver->resolve(env: [
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_COMMIT_BRANCH' => 'main',
            'GITLAB_TOKEN' => 'glpat-secret',
            'CI_JOB_TOKEN' => 'job-token',
            'CI_PROJECT_URL' => 'https://gitlab.com/sebb/quality-notes',
        ]);

        self::assertSame(CiProvider::GitLab, $context->provider);
        self::assertSame('main', $context->baseBranch);
        self::assertTrue($context->isDefaultBranchPush);
        self::assertNull($context->pullRequestId);
        self::assertSame('glpat-secret', $context->commentToken);
        self::assertSame('glpat-secret', $context->gitPushToken);
        self::assertSame('https://gitlab.com/sebb/quality-notes', $context->gitProjectUrl);
    }

    public function testBuildsAuthenticatedGitLabPushUrlsSafely(): void
    {
        $gitLabContext = new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: true,
            gitPushToken: 'tok+en/123',
            gitProjectUrl: 'https://gitlab.example.com/org/repo',
        );

        self::assertSame(
            'https://gitlab-ci-token:tok%2Ben%2F123@gitlab.example.com/org/repo.git',
            $gitLabContext->buildAuthenticatedPushUrl('https://gitlab.example.com/org/repo.git'),
        );
        self::assertSame(
            'https://gitlab-ci-token:tok%2Ben%2F123@gitlab.example.com:8443/org/repo.git',
            $gitLabContext->buildAuthenticatedPushUrl('https://gitlab-ci-token:old@gitlab.example.com:8443/org/repo.git'),
        );
        self::assertSame(
            'https://gitlab-ci-token:tok%2Ben%2F123@gitlab.example.com/org/repo.git',
            $gitLabContext->buildAuthenticatedPushUrl(null),
        );
        self::assertNull($gitLabContext->buildAuthenticatedPushUrl('git@gitlab.example.com:org/repo.git'));
        self::assertNull($gitLabContext->buildAuthenticatedPushUrl('/tmp/local-remote.git'));
        self::assertNull($gitLabContext->buildAuthenticatedPushUrl('https://user@/org/repo.git'));

        $gitLabNoProjectUrl = new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: true,
            gitPushToken: 'tok',
            gitProjectUrl: null,
        );
        self::assertNull($gitLabNoProjectUrl->buildAuthenticatedPushUrl(null));

        $gitHubContext = new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: true,
            gitPushToken: 'secret',
        );
        self::assertNull($gitHubContext->buildAuthenticatedPushUrl('https://github.com/org/repo.git'));
    }

    public function testResolvesGitHubPullRequestFromEventFileAndRef(): void
    {
        $eventFile = tempnam(sys_get_temp_dir(), 'qn-gh-event-');
        self::assertIsString($eventFile);
        file_put_contents($eventFile, json_encode(['pull_request' => ['number' => 77]], JSON_THROW_ON_ERROR));

        try {
            $resolver = new CiContextResolver();

            $fromEvent = $resolver->resolve(env: [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_BASE_REF' => 'main',
                'GITHUB_EVENT_PATH' => $eventFile,
                'GITHUB_REPOSITORY' => 'sebb/quality-notes',
                'GITHUB_RUN_ID' => '456',
                'GITHUB_STEP_SUMMARY' => '/tmp/summary.md',
                'GH_TOKEN' => 'ghp_123',
            ]);

            self::assertSame(CiProvider::GitHub, $fromEvent->provider);
            self::assertSame('main', $fromEvent->baseBranch);
            self::assertFalse($fromEvent->isDefaultBranchPush);
            self::assertSame('77', $fromEvent->pullRequestId);
            self::assertSame('ghp_123', $fromEvent->commentToken);
            self::assertSame('/tmp/summary.md', $fromEvent->stepSummaryPath);
            self::assertSame('https://github.com/sebb/quality-notes/actions/runs/456', $fromEvent->runUrl);
            self::assertEquals(
                new GitAuthor('github-actions[bot]', '41898282+github-actions[bot]@users.noreply.github.com'),
                $fromEvent->fallbackAuthor,
            );

            $fromRef = $resolver->resolve(env: [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_REF' => 'refs/pull/88/merge',
                'GITHUB_TOKEN' => 'tok_fallback',
            ]);
            self::assertSame('88', $fromRef->pullRequestId);
            self::assertSame('tok_fallback', $fromRef->commentToken);

            $fromPush = $resolver->resolve(
                requestedProvider: CiProvider::GitHub,
                baseBranchOverride: 'release',
                env: [
                    'GITHUB_EVENT_NAME' => 'push',
                    'GITHUB_REF_NAME' => 'release',
                    'GITHUB_PR_NUMBER' => '99',
                ],
            );
            self::assertTrue($fromPush->isDefaultBranchPush);
            self::assertSame('release', $fromPush->baseBranch);
            self::assertSame('99', $fromPush->pullRequestId);

            self::assertNull($resolver->resolve(env: [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_EVENT_PATH' => $eventFile . '.missing',
            ])->pullRequestId);

            file_put_contents($eventFile, '"not-an-array"');
            self::assertNull($resolver->resolve(env: [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_EVENT_PATH' => $eventFile,
            ])->pullRequestId);

            file_put_contents($eventFile, json_encode(['pull_request' => ['number' => 'not-a-number']], JSON_THROW_ON_ERROR));
            self::assertNull($resolver->resolve(env: [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_EVENT_PATH' => $eventFile,
            ])->pullRequestId);
        } finally {
            @unlink($eventFile);
        }
    }
}
