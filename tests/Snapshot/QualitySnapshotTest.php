<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;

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
        self::assertSame(['version'], array_keys($emptyDecoded));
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
        self::assertSame(['version', 'coverage'], array_keys($decoded));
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
          "complexity": {
            "project": {
              "max": 12
            },
            "items": {}
          },
          "future_metric": 123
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
        self::assertSame(['version', 'coverage', 'complexity', 'future_metric'], array_keys($mergedDecoded));
        self::assertSame(123, $mergedDecoded['future_metric']);
    }

    public function testRejectsLegacyFlatNoteFormat(): void
    {
        $serializer = new QualitySerializer();
        $legacyJson = '{"project":{"statements":50,"covered":40,"percentage":80.0},"items":{},"version":1}';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Legacy flat coverage note format is not supported.');
        $serializer->deserializeSnapshot($legacyJson);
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
}
