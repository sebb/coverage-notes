<?php

declare(strict_types=1);

namespace Sebb\QualityNotes;

use Psr\Container\ContainerInterface;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Application;

final readonly class ApplicationFactory
{
    public static function create(string $version = 'dev', ?ContainerInterface $container = null): Application
    {
        return new Application('quality-notes', $version, $container ?? ContainerFactory::create());
    }
}
