<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use JsonException;
use RuntimeException;

final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
    ) {
    }

    public function getHeader(string $name): ?string
    {
        $values = $this->headers[strtolower($name)] ?? null;
        if ($values === null || $values === []) {
            return null;
        }

        return $values[0];
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * @return array<mixed>
     */
    public function decodeJson(string $contextLabel): array
    {
        try {
            $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON in %s: %s', $contextLabel, $e->getMessage()), previous: $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Expected JSON object or array in %s.', $contextLabel));
        }

        return $decoded;
    }
}
