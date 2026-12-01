<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Serializer;

use InvalidArgumentException;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use stdClass;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class QualitySerializer
{
    private const int JSON_OPTIONS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    private const array KNOWN_SNAPSHOT_KEYS = ['version', 'coverage', 'complexity', 'types'];

    public function __construct(
        private SerializerInterface $serializer,
    ) {
    }

    public static function createDefault(): self
    {
        return new self(self::createDefaultSerializer());
    }

    public function serializeSnapshot(QualitySnapshot $snapshot): string
    {
        $json = $this->serializer->serialize($snapshot, JsonEncoder::FORMAT, [
            JsonEncode::OPTIONS => self::JSON_OPTIONS,
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        if ($snapshot->extra === []) {
            return $json . "\n";
        }

        /** @var stdClass $decoded */
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        foreach ($snapshot->extra as $key => $value) {
            $propertyName = (string) $key;
            if (!property_exists($decoded, $propertyName)) {
                $decoded->{$propertyName} = $value;
            }
        }

        return json_encode($decoded, self::JSON_OPTIONS | JSON_THROW_ON_ERROR) . "\n";
    }

    public function deserializeSnapshot(string $json): QualitySnapshot
    {
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('Quality note JSON must decode to an object.');
        }

        $properties = get_object_vars($decoded);
        if (!isset($properties['version']) || !is_int($properties['version']) || $properties['version'] < 1) {
            throw new InvalidArgumentException('Quality note JSON must contain a positive integer "version" field.');
        }

        $version = $properties['version'];
        if ($version > QualitySnapshot::CURRENT_VERSION) {
            return new QualitySnapshot(
                version: $version,
                coverage: null,
                extra: $this->extractExtraProperties($properties, includeCoverage: true),
            );
        }

        if (!array_key_exists('coverage', $properties) && array_key_exists('project', $properties)) {
            throw new InvalidArgumentException('Legacy flat coverage note format is not supported.');
        }

        /** @var QualitySnapshot $snapshot */
        $snapshot = $this->serializer->deserialize($json, QualitySnapshot::class, JsonEncoder::FORMAT);
        $extra = $this->extractExtraProperties($properties, includeCoverage: false);

        if ($extra === []) {
            return $snapshot;
        }

        return new QualitySnapshot(
            version: $snapshot->version,
            coverage: $snapshot->coverage,
            complexity: $snapshot->complexity,
            types: $snapshot->types,
            extra: $extra,
        );
    }

    /**
     * @param array<int|string, mixed> $properties
     *
     * @return array<array-key, mixed>
     */
    private function extractExtraProperties(array $properties, bool $includeCoverage): array
    {
        $excluded = $includeCoverage ? ['version'] : self::KNOWN_SNAPSHOT_KEYS;
        $extra = [];

        foreach ($properties as $key => $value) {
            $stringKey = (string) $key;
            if (!in_array($stringKey, $excluded, true)) {
                $extra[$stringKey] = $value;
            }
        }

        return $extra;
    }

    public function serializeDiff(QualityDiff $diff): string
    {
        return $this->serializer->serialize($diff, JsonEncoder::FORMAT, [
            JsonEncode::OPTIONS => self::JSON_OPTIONS,
        ]) . "\n";
    }

    public static function createDefaultSerializer(): Serializer
    {
        $phpDocExtractor = new PhpDocExtractor();
        $reflectionExtractor = new ReflectionExtractor();

        $propertyTypeExtractor = new PropertyInfoExtractor(
            listExtractors: [$reflectionExtractor],
            typeExtractors: [$phpDocExtractor, $reflectionExtractor],
            descriptionExtractors: [$phpDocExtractor],
            accessExtractors: [$reflectionExtractor],
            initializableExtractors: [$reflectionExtractor],
        );

        $objectNormalizer = new ObjectNormalizer(
            classMetadataFactory: new ClassMetadataFactory(new AttributeLoader()),
            nameConverter: new CamelCaseToSnakeCaseNameConverter(),
            propertyTypeExtractor: $propertyTypeExtractor,
        );

        return new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new ArrayDenormalizer(),
                $objectNormalizer,
            ],
            encoders: [
                new JsonEncoder(),
            ],
        );
    }
}
