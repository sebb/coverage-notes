<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CiHttpClient
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 5_242_880;
    public const int DEFAULT_MAX_REDIRECTS = 3;

    private HttpClientInterface $client;

    public function __construct(
        ?HttpClientInterface $client = null,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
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
        $currentMethod = $method;
        $currentUrl = $url;
        $currentBody = $body;

        for ($redirectCount = 0;; ++$redirectCount) {
            $response = $this->sendRequest($currentMethod, $currentUrl, $headers, $currentBody);
            $location = $this->extractRedirectLocation($response);
            if ($location === null) {
                return $response;
            }

            if ($redirectCount >= $this->maxRedirects) {
                throw new RuntimeException(sprintf('HTTP %s request to "%s" exceeded the maximum of %d redirects.', $method, $url, $this->maxRedirects));
            }

            $nextUrl = $this->resolveRedirectUrl($currentUrl, $location);
            if (!self::hasSameHttpsOrigin($currentUrl, $nextUrl)) {
                throw new RuntimeException(sprintf('Refusing to follow HTTP redirect from "%s" to a different or insecure origin "%s".', $currentUrl, $nextUrl));
            }

            if ($response->statusCode === 303 || (in_array($response->statusCode, [301, 302], true) && strtoupper($currentMethod) === 'POST')) {
                $currentMethod = 'GET';
                $currentBody = null;
            }

            $currentUrl = $nextUrl;
        }
    }

    public static function hasSameHttpsOrigin(string $baseUrl, string $candidateUrl): bool
    {
        $baseParts = parse_url($baseUrl);
        $candidateParts = parse_url($candidateUrl);
        if (!is_array($baseParts) || !is_array($candidateParts)) {
            return false;
        }

        $baseScheme = strtolower($baseParts['scheme'] ?? '');
        $candidateScheme = strtolower($candidateParts['scheme'] ?? '');
        $baseHost = strtolower($baseParts['host'] ?? '');
        $candidateHost = strtolower($candidateParts['host'] ?? '');
        if ($baseScheme !== 'https' || $candidateScheme !== 'https' || $baseHost === '' || $candidateHost === '') {
            return false;
        }

        return $baseHost === $candidateHost
            && ($baseParts['port'] ?? 443) === ($candidateParts['port'] ?? 443);
    }

    /**
     * @param array<string, string> $headers
     */
    private function sendRequest(string $method, string $url, array $headers, ?string $body): HttpResponse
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

    private function extractRedirectLocation(HttpResponse $response): ?string
    {
        if (!in_array($response->statusCode, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $location = $response->getHeader('location');

        return $location !== null && trim($location) !== '' ? trim($location) : null;
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (str_contains($location, '://')) {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }

        $parts = parse_url($baseUrl);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $port = is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '';

        return sprintf('https://%s%s%s', $host, $port, str_starts_with($location, '/') ? $location : '/' . $location);
    }
}
