<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;

final readonly class StreamHttpClient implements HttpClientInterface
{
    public function __construct(
        private float $timeoutSeconds = 15.0,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $httpOptions = [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => $this->timeoutSeconds,
            'protocol_version' => 1.1,
        ];

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = sprintf('%s: %s', $name, $value);
        }

        if ($headerLines !== []) {
            $httpOptions['header'] = implode("\r\n", $headerLines);
        }

        if ($body !== null) {
            $httpOptions['content'] = $body;
        }

        $context = stream_context_create(['http' => $httpOptions]);
        $lastError = null;

        set_error_handler(static function (int $severity, string $message) use (&$lastError): bool {
            $lastError = $message;

            return true;
        });

        try {
            $stream = fopen($url, 'rb', false, $context);
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            $detail = is_string($lastError) && $lastError !== '' ? ': ' . $lastError : '.';

            throw new RuntimeException(sprintf('HTTP %s request to "%s" failed%s', $method, $url, $detail));
        }

        try {
            $meta = stream_get_meta_data($stream);
            $rawBody = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        [$statusCode, $parsedHeaders] = $this->parseResponseHeaders($meta['wrapper_data'] ?? null);

        return new HttpResponse(
            statusCode: $statusCode,
            headers: $parsedHeaders,
            body: $rawBody !== false ? $rawBody : '',
        );
    }

    /**
     * @return array{0: int, 1: array<string, list<string>>}
     */
    private function parseResponseHeaders(mixed $wrapperData): array
    {
        if (!is_array($wrapperData)) {
            return [0, []];
        }

        $statusCode = 0;
        $headers = [];

        foreach ($wrapperData as $line) {
            if (!is_string($line)) {
                continue;
            }

            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $matches) === 1) {
                $statusCode = (int) $matches[1];
                $headers = [];
                continue;
            }

            $parts = explode(':', $line, 2);
            $name = strtolower(trim($parts[0]));
            $value = trim($parts[1] ?? '');
            if ($name !== '') {
                $headers[$name][] = $value;
            }
        }

        return [$statusCode, $headers];
    }
}
