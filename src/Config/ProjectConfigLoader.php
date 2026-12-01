<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Config;

use InvalidArgumentException;
use JsonException;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;

final readonly class ProjectConfigLoader
{
    /** @var list<string> */
    private const array ALLOWED_TOP_LEVEL_KEYS = [
        '$schema',
        'clover',
        'source',
        'ref',
        'remote',
        'base-branch',
        'strategy',
        'gitlab-codequality',
        'markdown-out',
        'gates',
    ];

    /** @var list<string> */
    private const array ALLOWED_GATE_KEYS = [
        'fail-under',
        'max-drop',
        'max-crap',
        'max-cognitive-complexity',
        'max-complexity-increase',
        'min-type-coverage',
        'max-type-coverage-drop',
        'new-file-coverage-threshold',
    ];

    public function load(?string $explicitPath = null, ?string $workspaceRoot = null): ProjectConfig
    {
        $configPath = $this->resolveConfigPath($explicitPath, $workspaceRoot);
        if ($configPath === null) {
            return new ProjectConfig();
        }

        $data = $this->decodeConfigFile($configPath);
        $this->assertAllowedKeys($data, self::ALLOWED_TOP_LEVEL_KEYS, $configPath, 'configuration');

        $gatesData = $data['gates'] ?? null;
        $gates = $gatesData === null
            ? new QualityGates()
            : $this->parseGates($gatesData, $configPath);

        $realPath = realpath($configPath);

        return new ProjectConfig(
            clover: $this->parseNullableString($data['clover'] ?? null, 'clover', $configPath),
            source: $this->parseSource($data['source'] ?? null, $configPath),
            ref: $this->parseNullableString($data['ref'] ?? null, 'ref', $configPath),
            remote: $this->parseNullableString($data['remote'] ?? null, 'remote', $configPath),
            baseBranch: $this->parseNullableString($data['base-branch'] ?? null, 'base-branch', $configPath),
            strategy: $this->parseStrategy($data['strategy'] ?? null, $configPath),
            gitlabCodequality: $this->parseNullableString($data['gitlab-codequality'] ?? null, 'gitlab-codequality', $configPath),
            markdownOut: $this->parseNullableString($data['markdown-out'] ?? null, 'markdown-out', $configPath),
            gates: $gates,
            baseDirectory: dirname($realPath !== false ? $realPath : $configPath),
        );
    }

    private function resolveConfigPath(?string $explicitPath, ?string $workspaceRoot): ?string
    {
        if ($explicitPath !== null) {
            $candidate = $explicitPath;
            if (!$this->isAbsolutePath($candidate) && !is_file($candidate) && $workspaceRoot !== null) {
                $candidate = rtrim($workspaceRoot, '/\\') . '/' . $candidate;
            }

            if (!is_file($candidate)) {
                throw new InvalidArgumentException(sprintf('Configuration file "%s" does not exist or is not readable.', $explicitPath));
            }

            return $candidate;
        }

        $searchRoot = $workspaceRoot ?? (getcwd() ?: '.');
        $candidate = rtrim($searchRoot, '/\\') . '/' . ProjectConfig::DEFAULT_FILENAME;

        return is_file($candidate) ? $candidate : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeConfigFile(string $configPath): array
    {
        $raw = @file_get_contents($configPath);
        if ($raw === false) {
            throw new InvalidArgumentException(sprintf('Configuration file "%s" is not readable.', $configPath));
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(sprintf('Invalid JSON in configuration file "%s": %s', $configPath, $e->getMessage()), 0, $e);
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new InvalidArgumentException(sprintf('Configuration file "%s" must contain a JSON object at the root.', $configPath));
        }

        $result = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException(sprintf('Configuration file "%s" must contain a JSON object with string keys.', $configPath));
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $data
     * @param list<string>        $allowedKeys
     */
    private function assertAllowedKeys(array $data, array $allowedKeys, string $configPath, string $section): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new InvalidArgumentException(sprintf('Unknown key "%s" in %s (%s).', (string) $key, $section, $configPath));
            }
        }
    }

    private function parseNullableString(mixed $value, string $key, string $configPath): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-empty string.', $key, $configPath));
        }

        return $value;
    }

    /**
     * @return ?list<string>
     */
    private function parseSource(mixed $value, string $configPath): ?array
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "source" in "%s" must be a non-empty array of strings.', $configPath));
        }

        $sources = [];
        foreach ($value as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException(sprintf('Configuration key "source" in "%s" must contain only non-empty strings.', $configPath));
            }
            $sources[] = $entry;
        }

        return $sources;
    }

    private function parseStrategy(mixed $value, string $configPath): ?BaselineResolutionStrategy
    {
        $raw = $this->parseNullableString($value, 'strategy', $configPath);
        if ($raw === null) {
            return null;
        }

        $strategy = BaselineResolutionStrategy::tryFrom($raw);
        if ($strategy === null) {
            throw new InvalidArgumentException(sprintf('Configuration key "strategy" in "%s" must be "merge-base" or "direct".', $configPath));
        }

        return $strategy;
    }

    private function parseGates(mixed $value, string $configPath): QualityGates
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException(sprintf('Configuration key "gates" in "%s" must be a JSON object.', $configPath));
        }

        $this->assertAllowedKeys($value, self::ALLOWED_GATE_KEYS, $configPath, 'gates');

        return new QualityGates(
            failUnder: $this->parsePercentage($value['fail-under'] ?? null, 'gates.fail-under', $configPath),
            maxDrop: $this->parsePercentage($value['max-drop'] ?? null, 'gates.max-drop', $configPath),
            maxCrap: $this->parseNonNegativeFloat($value['max-crap'] ?? null, 'gates.max-crap', $configPath),
            maxCognitiveComplexity: $this->parseNonNegativeInt($value['max-cognitive-complexity'] ?? null, 'gates.max-cognitive-complexity', $configPath),
            maxComplexityIncrease: $this->parseNonNegativeInt($value['max-complexity-increase'] ?? null, 'gates.max-complexity-increase', $configPath),
            minTypeCoverage: $this->parsePercentage($value['min-type-coverage'] ?? null, 'gates.min-type-coverage', $configPath),
            maxTypeCoverageDrop: $this->parsePercentage($value['max-type-coverage-drop'] ?? null, 'gates.max-type-coverage-drop', $configPath),
            newFileCoverageThreshold: $this->parsePercentage($value['new-file-coverage-threshold'] ?? null, 'gates.new-file-coverage-threshold', $configPath),
        );
    }

    private function parsePercentage(mixed $value, string $key, string $configPath): ?float
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a number between 0 and 100.', $key, $configPath));
        }

        $float = (float) $value;
        if ($float < 0.0 || $float > 100.0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be between 0 and 100.', $key, $configPath));
        }

        return $float;
    }

    private function parseNonNegativeFloat(mixed $value, string $key, string $configPath): ?float
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-negative number.', $key, $configPath));
        }

        $float = (float) $value;
        if ($float < 0.0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be greater than or equal to 0.', $key, $configPath));
        }

        return $float;
    }

    private function parseNonNegativeInt(mixed $value, string $key, string $configPath): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-negative integer.', $key, $configPath));
        }

        return $value;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:[\/\\\\]/', $path) === 1;
    }
}
