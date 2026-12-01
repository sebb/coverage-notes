<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Ci;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CiHttpClientTest extends TestCase
{
    public function testPerformsHttpsGetAndPostWithNoRedirects(): void
    {
        $capturedOptions = [];
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
            $capturedOptions[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
            ];

            return new MockResponse('{"ok":true}', [
                'http_code' => 201,
                'response_headers' => ['X-Custom' => 'yes'],
            ]);
        });

        $client = new CiHttpClient($mock);
        $response = $client->request(
            'POST',
            'https://api.example.com/items',
            ['Authorization' => 'Bearer tok'],
            '{"a":1}',
        );

        self::assertSame(201, $response->statusCode);
        self::assertSame('yes', $response->getHeader('x-custom'));
        self::assertSame(['ok' => true], $response->decodeJson('ok'));
        self::assertCount(1, $capturedOptions);
        self::assertSame('POST', $capturedOptions[0]['method']);
        self::assertSame('https://api.example.com/items', $capturedOptions[0]['url']);
        self::assertSame(0, $capturedOptions[0]['options']['max_redirects']);
    }

    public function testFollowsBoundedSameOriginHttpsRedirects(): void
    {
        $calls = [];
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [
                'method' => $method,
                'url' => $url,
                'body' => $options['body'] ?? null,
            ];

            return match (count($calls)) {
                1 => new MockResponse('', [
                    'http_code' => 307,
                    'response_headers' => ['Location' => '//api.example.com:8443/v2/items'],
                ]),
                2 => new MockResponse('', [
                    'http_code' => 301,
                    'response_headers' => ['Location' => '/v2/items/final'],
                ]),
                default => new MockResponse('{"done":true}', ['http_code' => 200]),
            };
        });

        $response = (new CiHttpClient($mock))->request(
            'POST',
            'https://api.example.com:8443/v1/items',
            ['Authorization' => 'Bearer tok'],
            '{"a":1}',
        );

        self::assertSame(['done' => true], $response->decodeJson('redirect'));
        self::assertCount(3, $calls);
        self::assertSame('POST', $calls[1]['method']);
        self::assertSame('https://api.example.com:8443/v2/items', $calls[1]['url']);
        self::assertSame('{"a":1}', $calls[1]['body']);
        self::assertSame('GET', $calls[2]['method']);
        self::assertSame('https://api.example.com:8443/v2/items/final', $calls[2]['url']);
        self::assertNull($calls[2]['body']);
    }

    public function testRefusesCrossOriginAndInsecureRedirectsWithoutSecondRequest(): void
    {
        foreach ([
            'https://evil.example.com/steal',
            'http://api.example.com/downgrade',
        ] as $location) {
            $callCount = 0;
            $mock = new MockHttpClient(static function () use (&$callCount, $location): MockResponse {
                ++$callCount;

                return new MockResponse('', [
                    'http_code' => 302,
                    'response_headers' => ['Location' => $location],
                ]);
            });

            try {
                (new CiHttpClient($mock))->request('GET', 'https://api.example.com/user');
                self::fail('Expected cross-origin/insecure redirect exception for ' . $location);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Refusing to follow HTTP redirect', $e->getMessage());
                self::assertSame(1, $callCount);
            }
        }
    }

    public function testThrowsWhenExceedingMaximumRedirectHops(): void
    {
        $mock = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://api.example.com/step2']]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://api.example.com/step3']]),
        ]);

        $client = new CiHttpClient($mock, maxRedirects: 1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeded the maximum of 1 redirects.');
        $client->request('GET', 'https://api.example.com/step1');
    }

    public function testRefusesNonHttpsUrls(): void
    {
        $client = new CiHttpClient(new MockHttpClient());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to send CI HTTP request to non-HTTPS URL "http://gitlab.example.com/api/v4/user".');
        $client->request('GET', 'http://gitlab.example.com/api/v4/user');
    }

    public function testEnforcesMaximumResponseByteLimit(): void
    {
        $mock = new MockHttpClient([
            new MockResponse(['12345', '67890'], ['http_code' => 200]),
        ]);

        $client = new CiHttpClient($mock, maxResponseBytes: 8);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeded the 8-byte limit');
        $client->request('GET', 'https://api.example.com/huge');
    }

    public function testWrapsTransportExceptionsAsRuntimeException(): void
    {
        $mock = new MockHttpClient([
            new MockResponse([new TransportException('Connection reset')]),
        ]);

        $client = new CiHttpClient($mock);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP GET request to "https://api.example.com/fail" failed');
        $client->request('GET', 'https://api.example.com/fail');
    }
}
