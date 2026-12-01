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
            '../src/ApplicationFactory.php',
            '../src/DependencyInjection/',
            '../src/Git/GitNotesStorage.php',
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
