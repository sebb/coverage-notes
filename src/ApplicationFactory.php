<?php

declare(strict_types=1);

namespace Sebb\QualityNotes;

use Psr\Container\ContainerInterface;
use RuntimeException;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;

final readonly class ApplicationFactory
{
    public static function create(string $version = 'dev', ?ContainerInterface $container = null): Application
    {
        $container ??= ContainerFactory::create();
        $commandLoader = $container->get('console.command_loader');

        if (!$commandLoader instanceof CommandLoaderInterface) {
            throw new RuntimeException('Container service "console.command_loader" must implement CommandLoaderInterface.');
        }

        $application = new Application('quality-notes', $version);
        $application->setCommandLoader($commandLoader);

        return $application;
    }
}
