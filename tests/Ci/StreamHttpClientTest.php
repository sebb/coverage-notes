<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Ci;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\StreamHttpClient;
use Symfony\Component\Process\Process;

final class StreamHttpClientTest extends TestCase
{
    public function testPerformsGetPostRedirectsAndErrorStatusHandling(): void
    {
        $routerFile = tempnam(sys_get_temp_dir(), 'qn-http-router-');
        self::assertIsString($routerFile);

        $routerScript = <<<'PHP'
<?php
$uri = $_SERVER['REQUEST_URI'] ?? '/';
if ($uri === '/redirect') {
    header('Location: /echo', true, 302);
    header('X-Redirect-Header: ignored');
    exit;
}
if ($uri === '/not-found') {
    http_response_code(404);
    header('X-Custom: nope');
    echo 'missing';
    exit;
}
header('Content-Type: application/json');
header('X-Custom: ok');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $uri,
    'token' => $_SERVER['HTTP_X_TEST_TOKEN'] ?? null,
    'body' => file_get_contents('php://input'),
], JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($routerFile, $routerScript);

        $port = $this->findFreePort();
        $server = new Process(['php', '-S', sprintf('127.0.0.1:%d', $port), $routerFile]);
        $server->start();

        try {
            $baseUrl = sprintf('http://127.0.0.1:%d', $port);
            $this->waitForServer($baseUrl);

            $client = new StreamHttpClient(timeoutSeconds: 5.0);

            $postResponse = $client->request(
                'POST',
                $baseUrl . '/echo',
                ['X-Test-Token' => 'abc', 'Content-Type' => 'application/json'],
                '{"hello":"world"}',
            );
            self::assertSame(200, $postResponse->statusCode);
            self::assertSame('ok', $postResponse->getHeader('x-custom'));
            self::assertSame([
                'method' => 'POST',
                'uri' => '/echo',
                'token' => 'abc',
                'body' => '{"hello":"world"}',
            ], $postResponse->decodeJson('echo'));

            $redirectResponse = $client->request('GET', $baseUrl . '/redirect');
            self::assertSame(200, $redirectResponse->statusCode);
            self::assertNull($redirectResponse->getHeader('x-redirect-header'));
            self::assertSame('ok', $redirectResponse->getHeader('x-custom'));

            $notFoundResponse = $client->request('GET', $baseUrl . '/not-found');
            self::assertSame(404, $notFoundResponse->statusCode);
            self::assertSame('missing', $notFoundResponse->body);
        } finally {
            $server->stop(0);
            @unlink($routerFile);
        }
    }

    public function testThrowsRuntimeExceptionOnConnectionFailure(): void
    {
        $unusedPort = $this->findFreePort();
        $client = new StreamHttpClient(timeoutSeconds: 1.0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP GET request to');
        $client->request('GET', sprintf('http://127.0.0.1:%d/unreachable', $unusedPort));
    }

    private function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($socket, sprintf('Failed to allocate test port: %s', $errstr));

        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);

        $parts = explode(':', $name);

        return (int) end($parts);
    }

    private function waitForServer(string $url): void
    {
        for ($i = 0; $i < 40; ++$i) {
            $socket = @stream_socket_client(str_replace('http://', 'tcp://', $url), $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(50_000);
        }

        self::fail(sprintf('Built-in PHP server did not start at %s.', $url));
    }
}
