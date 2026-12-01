<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Report;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Report\GitLabCodeQualityFormatter;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class GitLabCodeQualityFormatterTest extends TestCase
{
    public function testEmptyDiffOutputsEmptyJsonArray(): void
    {
        $formatter = new GitLabCodeQualityFormatter();

        $json = $formatter->format(new QualityDiff());

        self::assertSame("[]\n", $json);
    }

    public function testFormatsAllFindingTypesWithStableUniqueFingerprintsAndDeterministicSorting(): void
    {
        $metadata = new SourceMetadata(
            itemLocations: [
                'App\Service\OrderService' => new ItemLocation('src/Service/OrderService.php', 12),
                'App\Service\NewService' => new ItemLocation('src/Service/NewService.php', 8),
                'App\Service\TinyNewService' => new ItemLocation('src/Service/TinyNewService.php', 5),
                'src/helpers.php' => new ItemLocation('src/helpers.php', 1),
            ],
            cognitiveHotspots: [
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 45, 32.0),
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 99, 18.0),
                new MethodHotspot('src/helpers.php', 'helperFn', 'src/helpers.php', 20, 17.0),
            ],
            crapHotspots: [
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 45, 65.5),
                new MethodHotspot('src/helpers.php', 'helperFn', 'src/helpers.php', 20, 35.0),
            ],
        );

        $coverageDiff = new CoverageDiff(
            current: new CoverageSummary(new ItemMetrics(100, 75, maxCrap: 65.5, crapHotspots: 2)),
            changedItems: [
                'App\Service\OrderService' => new ItemDiff(
                    'App\Service\OrderService',
                    ItemChangeType::Modified,
                    new ItemMetrics(50, 45), // 90%
                    new ItemMetrics(50, 38), // 76% -> -14% (major)
                ),
                'App\Service\NewService' => new ItemDiff(
                    'App\Service\NewService',
                    ItemChangeType::Added,
                    null,
                    new ItemMetrics(20, 0), // 0% (major)
                ),
                'App\Service\TinyNewService' => new ItemDiff(
                    'App\Service\TinyNewService',
                    ItemChangeType::Added,
                    null,
                    new ItemMetrics(20, 10), // 50% (< 80% threshold -> minor)
                ),
                'App\MissingLocation' => new ItemDiff(
                    'App\MissingLocation',
                    ItemChangeType::Modified,
                    new ItemMetrics(10, 10),
                    new ItemMetrics(10, 5), // skipped because no location
                ),
                'src/procedural.php' => new ItemDiff(
                    'src/procedural.php',
                    ItemChangeType::Modified,
                    new ItemMetrics(10, 10),
                    new ItemMetrics(10, 9), // -10% -> major, resolved via .php fallback
                ),
            ],
        );

        $complexityDiff = new ComplexityDiff(
            current: new ComplexitySummary(
                new ComplexityProjectMetrics(2, 2, 3, 100, new ComplexityDistribution(20, 6.67, 10), new ComplexityDistribution(67, 22.33, 32, 3)),
                ['App\Service\OrderService' => new ComplexityItemMetrics(2, 80, new ComplexityDistribution(12, 6.0, 8), new ComplexityDistribution(50, 25.0, 32, 2))],
            ),
        );

        $typesDiff = new TypeCoverageDiff(
            current: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            changedItems: [
                'App\Service\OrderService' => new TypeCoverageItemDiff(
                    'App\Service\OrderService',
                    ItemChangeType::Modified,
                    new TypeBucket(20, 20), // 100%
                    new TypeBucket(19, 20), // 95% -> -5% (minor)
                ),
                'App\UnresolvedTypeClass' => new TypeCoverageItemDiff(
                    'App\UnresolvedTypeClass',
                    ItemChangeType::Modified,
                    new TypeBucket(10, 10),
                    new TypeBucket(5, 10), // skipped because no location
                ),
            ],
        );

        $diff = new QualityDiff(
            coverage: $coverageDiff,
            complexity: $complexityDiff,
            types: $typesDiff,
            metadata: $metadata,
        );

        $formatter = new GitLabCodeQualityFormatter();
        $json = $formatter->format($diff, newFileCoverageThreshold: 80.0);
        $decoded = $this->decodeFindings($json);

        self::assertCount(10, $decoded);

        // Verify all fingerprints are unique 64-char SHA-256 hex strings
        $fingerprints = array_column($decoded, 'fingerprint');
        self::assertCount(10, array_unique($fingerprints));
        foreach ($fingerprints as $fp) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $fp);
        }

        // Verify deterministic sorting by path, line, check_name
        self::assertSame('src/Service/NewService.php', $decoded[0]['location']['path']);
        self::assertSame(8, $decoded[0]['location']['lines']['begin']);
        self::assertSame('quality-notes/low-new-file-coverage', $decoded[0]['check_name']);
        self::assertSame('major', $decoded[0]['severity']);

        self::assertSame('src/Service/OrderService.php', $decoded[1]['location']['path']);
        self::assertSame(12, $decoded[1]['location']['lines']['begin']);

        // Procedural function formatting uses fn() without Class:: prefix
        $helperFindings = array_values(array_filter(
            $decoded,
            static fn (array $item): bool => $item['location']['path'] === 'src/helpers.php',
        ));
        self::assertCount(2, $helperFindings);
        self::assertStringContainsString('helperFn()', $helperFindings[0]['description']);
        self::assertStringNotContainsString('::helperFn()', $helperFindings[0]['description']);

        // Procedural .php fallback location
        $proceduralFindings = array_values(array_filter(
            $decoded,
            static fn (array $item): bool => $item['location']['path'] === 'src/procedural.php',
        ));
        self::assertCount(1, $proceduralFindings);
        self::assertSame(1, $proceduralFindings[0]['location']['lines']['begin']);
        self::assertSame('major', $proceduralFindings[0]['severity']);

        // Stability check: changing line number and metric value keeps same fingerprint
        $updatedMetadata = new SourceMetadata(
            itemLocations: $metadata->itemLocations,
            cognitiveHotspots: [
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 50, 40.0),
            ],
        );
        $updatedJson = $formatter->format(new QualityDiff(complexity: $complexityDiff, metadata: $updatedMetadata));
        $updatedDecoded = $this->decodeFindings($updatedJson);
        self::assertCount(1, $updatedDecoded);

        $originalProcessCog = array_values(array_filter(
            $decoded,
            static fn (array $item): bool => $item['check_name'] === 'quality-notes/cognitive-complexity-hotspot'
                && $item['location']['lines']['begin'] === 45,
        ));
        self::assertCount(1, $originalProcessCog);
        self::assertSame($originalProcessCog[0]['fingerprint'], $updatedDecoded[0]['fingerprint']);
    }

    public function testMetadataIsIgnoredByQualitySerializer(): void
    {
        $metadata = new SourceMetadata(
            itemLocations: ['App\Demo' => new ItemLocation('src/Demo.php', 10)],
            cognitiveHotspots: [new MethodHotspot('App\Demo', 'run', 'src/Demo.php', 15, 20.0)],
            crapHotspots: [new MethodHotspot('App\Demo', 'run', 'src/Demo.php', 15, 40.0)],
        );

        $serializer = new QualitySerializer();
        $snapshotWithMeta = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(10, 8), metadata: $metadata),
            metadata: $metadata,
        );
        $snapshotWithoutMeta = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(10, 8)),
        );

        self::assertSame(
            $serializer->serializeSnapshot($snapshotWithoutMeta),
            $serializer->serializeSnapshot($snapshotWithMeta),
        );

        $diffWithMeta = new QualityDiff(
            coverage: new CoverageDiff(new CoverageSummary(new ItemMetrics(10, 8))),
            metadata: $metadata,
        );
        $diffWithoutMeta = new QualityDiff(
            coverage: new CoverageDiff(new CoverageSummary(new ItemMetrics(10, 8))),
        );

        self::assertSame(
            $serializer->serializeDiff($diffWithoutMeta),
            $serializer->serializeDiff($diffWithMeta),
        );
    }

    /**
     * @return list<array{description: string, check_name: string, fingerprint: string, severity: string, location: array{path: string, lines: array{begin: int}}}>
     */
    private function decodeFindings(string $json): array
    {
        /** @var list<array{description: string, check_name: string, fingerprint: string, severity: string, location: array{path: string, lines: array{begin: int}}}> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
