<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface as SymfonyHttpClientInterface;

final readonly class CiHttpClient
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 5_242_880;

    private SymfonyHttpClientInterface $client;

    public function __construct(
        ?SymfonyHttpClientInterface $client = null,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ) {
        $this->client = $client ?? HttpClient::create([
            'max_redirects' => 0,
            'timeout' => 15.0,
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException(sprintf('Refusing to send CI HTTP request to non-HTTPS URL "%s".', $url));
        }

        $options = [
            'headers' => $headers,
            'max_redirects' => 0,
        ];

        if ($body !== null) {
            $options['body'] = $body;
        }

        $content = '';
        $bytes = 0;

        try {
            $response = $this->client->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);

            foreach ($this->client->stream($response) as $chunk) {
                $piece = $chunk->getContent();
                if ($piece === '') {
                    continue;
                }

                $bytes += strlen($piece);
                if ($bytes > $this->maxResponseBytes) {
                    $response->cancel();

                    throw new RuntimeException(sprintf('HTTP %s response from "%s" exceeded the %d-byte limit.', $method, $url, $this->maxResponseBytes));
                }

                $content .= $piece;
            }
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException(sprintf('HTTP %s request to "%s" failed: %s', $method, $url, $e->getMessage()), previous: $e);
        }

        return new HttpResponse(
            statusCode: $statusCode,
            headers: $responseHeaders,
            body: $content,
        );
    }
}
