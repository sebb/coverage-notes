<?php

declare(strict_types=1);

use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Sebb\QualityNotes\Git\GitNotesStorageFactory;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure();

    $services->load('Sebb\\QualityNotes\\', '../src/')
        ->exclude([
            '../src/Analysis/AnalysisResult.php',
            '../src/Analysis/ComplexityAccumulator.php',
            '../src/ApplicationFactory.php',
            '../src/Ci/CiContext.php',
            '../src/Ci/CiMode.php',
            '../src/Ci/CiProvider.php',
            '../src/Ci/CommentAction.php',
            '../src/Ci/HttpResponse.php',
            '../src/Command/HistoryTarget.php',
            '../src/Complexity/',
            '../src/Coverage/CoverageSummary.php',
            '../src/Coverage/ItemMetrics.php',
            '../src/DependencyInjection/',
            '../src/Diff/*Diff.php',
            '../src/Diff/ItemChangeType.php',
            '../src/Diff/QualityGates.php',
            '../src/Git/BaselineResolutionStrategy.php',
            '../src/Git/GitAuthor.php',
            '../src/Git/GitNotesStorage.php',
            '../src/Git/GitRemoteAuth.php',
            '../src/Git/HistoryEntry.php',
            '../src/Git/ResolvedBaseline.php',
            '../src/Report/CodeQualityFinding.php',
            '../src/Report/CodeQualityReport.php',
            '../src/Report/CodeQualitySeverity.php',
            '../src/Report/ReportFormat.php',
            '../src/Snapshot/ItemLocation.php',
            '../src/Snapshot/MethodHotspot.php',
            '../src/Snapshot/MetricSection.php',
            '../src/Snapshot/QualitySnapshot.php',
            '../src/Snapshot/SourceMetadata.php',
            '../src/Types/',
        ]);

    $services->set(SerializerInterface::class)
        ->factory([QualitySerializer::class, 'createDefaultSerializer']);

    $services->set(HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0, 'timeout' => 15.0]]);

    $services->set(ParserFactory::class);

    $services->set(Parser::class)
        ->factory([service(ParserFactory::class), 'createForNewestSupportedVersion']);

    $services->set(NodeFinder::class);

    $services->alias(GitNotesStorageFactoryInterface::class, GitNotesStorageFactory::class);
};
