<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use PHPUnit\Framework\TestCase;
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

    public function testSerializationOmitsNullSectionsAndIgnoresUnknownTopLevelKeys(): void
    {
        $serializer = new QualitySerializer();

        $emptyJson = $serializer->serializeSnapshot(new QualitySnapshot());
        self::assertStringContainsString('"version": 1', $emptyJson);
        self::assertStringNotContainsString('"coverage"', $emptyJson);

        $snapshot = new QualitySnapshot(
            coverage: new CoverageSummary(
                project: new ItemMetrics(statements: 50, covered: 40),
                items: ['App\Service\Foo' => new ItemMetrics(statements: 50, covered: 40)],
            ),
        );

        $json = $serializer->serializeSnapshot($snapshot);
        self::assertStringContainsString('"version": 1', $json);
        self::assertStringContainsString('"coverage": {', $json);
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
            }
          },
          "future_metric": 123
        }
        JSON;

        $deserialized = $serializer->deserializeSnapshot($forwardCompatibleJson);
        self::assertSame(1, $deserialized->version);
        self::assertNotNull($deserialized->coverage);
        self::assertSame(80.0, $deserialized->coverage->project->percentage);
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
