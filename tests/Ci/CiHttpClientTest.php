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
