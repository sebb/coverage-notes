<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageProjectMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualitySnapshotTest extends TestCase
{
    public function testDefaultsAndSectionHelpers(): void
    {
        $empty = new QualitySnapshot();

        self::assertSame(1, $empty->version);
        self::assertTrue($empty->isEmpty());
        self::assertFalse($empty->hasSection(MetricSection::Coverage));

        $withCoverage = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 85)),
        );

        self::assertFalse($withCoverage->isEmpty());
        self::assertTrue($withCoverage->hasSection(MetricSection::Coverage));
    }

    public function testSerializationOmitsNullSectionsAndPreservesUnknownTopLevelKeys(): void
    {
        $serializer = new QualitySerializer();

        $emptyJson = $serializer->serializeSnapshot(new QualitySnapshot());
        $emptyDecoded = json_decode($emptyJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($emptyDecoded);
        self::assertEqualsCanonicalizing(['version'], array_keys($emptyDecoded));
        self::assertSame(1, $emptyDecoded['version']);

        $snapshot = new QualitySnapshot(
            coverage: new CoverageSummary(
                project: new ItemMetrics(statements: 50, covered: 40),
                items: ['App\Service\Foo' => new ItemMetrics(statements: 50, covered: 40)],
            ),
        );

        $json = $serializer->serializeSnapshot($snapshot);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', 'coverage'], array_keys($decoded));
        self::assertEquals($snapshot, $serializer->deserializeSnapshot($json));

        $forwardCompatibleJson = <<<'JSON'
        {
          "version": 1,
          "coverage": {
            "project": {
              "statements": 50,
              "covered": 40,
              "percentage": 80.0
            },
            "items": {}
          },
          "duplication": {
            "project": {
              "percentage": 3.5
            },
            "items": {}
          },
          "future_metric": 123,
          "123": {
            "score": 1
          }
        }
        JSON;

        $deserialized = $serializer->deserializeSnapshot($forwardCompatibleJson);
        self::assertSame(1, $deserialized->version);
        self::assertNotNull($deserialized->coverage);
        self::assertSame(80.0, $deserialized->coverage->project->percentage);

        $merged = $deserialized->merge(new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 50, covered: 45)),
        ));
        $mergedJson = $serializer->serializeSnapshot($merged);
        self::assertStringContainsString('"items": {}', $mergedJson);
        $mergedDecoded = json_decode($mergedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($mergedDecoded);
        self::assertEqualsCanonicalizing(['version', 'coverage', 'duplication', 'future_metric', '123'], array_keys($mergedDecoded));
        self::assertSame(123, $mergedDecoded['future_metric']);
        self::assertSame(['score' => 1], $mergedDecoded['123']);
    }

    public function testNumericExtraKeysSurviveMergeWithoutRenumbering(): void
    {
        $serializer = new QualitySerializer();
        $first = $serializer->deserializeSnapshot('{"version":1,"10":{"score":1},"20":{"score":2}}');
        $second = $serializer->deserializeSnapshot('{"version":1,"20":{"score":9},"30":{"score":3}}');

        $mergedJson = $serializer->serializeSnapshot($first->merge($second));
        $decoded = json_decode($mergedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', '10', '20', '30'], array_keys($decoded));
        self::assertSame(['score' => 1], $decoded['10']);
        self::assertSame(['score' => 9], $decoded['20']);
        self::assertSame(['score' => 3], $decoded['30']);
    }

    public function testRejectsLegacyFlatNoteFormat(): void
    {
        $serializer = new QualitySerializer();
        $legacyJson = '{"project":{"statements":50,"covered":40,"percentage":80.0},"items":{},"version":1}';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Legacy flat coverage note format is not supported.');
        $serializer->deserializeSnapshot($legacyJson);
    }

    public function testRejectsZeroAndNegativeVersions(): void
    {
        $serializer = new QualitySerializer();

        foreach ([0, -1] as $invalidVersion) {
            try {
                $serializer->deserializeSnapshot(sprintf('{"version":%d}', $invalidVersion));
                self::fail(sprintf('Expected InvalidArgumentException for version %d.', $invalidVersion));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('positive integer "version"', $e->getMessage());
            }
        }
    }

    public function testUnsupportedNewerVersionIsNotEmptyAndRefusesMerge(): void
    {
        $serializer = new QualitySerializer();
        $v2Json = '{"version":2,"coverage":{"project":{"statements":50,"covered":40,"percentage":80.0}},"complexity":{"max":5}}';

        $v2Snapshot = $serializer->deserializeSnapshot($v2Json);
        self::assertSame(2, $v2Snapshot->version);
        self::assertFalse($v2Snapshot->isEmpty());
        self::assertFalse($v2Snapshot->hasSection(MetricSection::Coverage));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported schema version');
        $v2Snapshot->merge(new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 50, covered: 45)),
        ));
    }

    public function testMergePreservesExistingSectionsAndOverwritesIncomingOnes(): void
    {
        $base = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 80)),
        );

        $preserved = $base->merge(new QualitySnapshot());
        self::assertNotNull($preserved->coverage);
        self::assertSame(80.0, $preserved->coverage->project->percentage);

        $incoming = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 90)),
        );
        $overwritten = $base->merge($incoming);
        self::assertNotNull($overwritten->coverage);
        self::assertSame(90.0, $overwritten->coverage->project->percentage);
    }

    public function testFullThreeSectionRoundTripAndPartialMerge(): void
    {
        $serializer = new QualitySerializer();

        $coverage = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 88, maxCrap: 14.5, crapHotspots: 0),
            items: ['App\Foo' => new ItemMetrics(statements: 100, covered: 88, maxCrap: 14.5, crapHotspots: 0)],
        );
        $complexity = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 3,
                ncloc: 45,
                cyclomatic: new ComplexityDistribution(total: 8, avg: 2.67, max: 4),
                cognitive: new ComplexityDistribution(total: 6, avg: 2.0, max: 4, hotspots: 0),
            ),
            items: [
                'App\Foo' => new ComplexityItemMetrics(
                    methods: 3,
                    ncloc: 45,
                    cyclomatic: new ComplexityDistribution(total: 8, avg: 2.67, max: 4),
                    cognitive: new ComplexityDistribution(total: 6, avg: 2.0, max: 4, hotspots: 0),
                ),
            ],
        );
        $types = new TypeCoverageSummary(
            project: new TypeCoverageProjectMetrics(
                typed: 9,
                total: 10,
                params: new TypeBucket(4, 5),
                returns: new TypeBucket(3, 3),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Foo' => new TypeBucket(9, 10),
            ],
        );

        $full = new QualitySnapshot(coverage: $coverage, complexity: $complexity, types: $types);
        self::assertTrue($full->hasSection(MetricSection::Coverage));
        self::assertTrue($full->hasSection(MetricSection::Complexity));
        self::assertTrue($full->hasSection(MetricSection::Types));

        $json = $serializer->serializeSnapshot($full);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', 'coverage', 'complexity', 'types'], array_keys($decoded));
        self::assertEquals($full, $serializer->deserializeSnapshot($json));

        $coverageOnly = new QualitySnapshot(coverage: $coverage);
        $astOnly = new QualitySnapshot(complexity: $complexity, types: $types);
        $merged = $coverageOnly->merge($astOnly);
        self::assertEquals($full, $merged);
    }
}
