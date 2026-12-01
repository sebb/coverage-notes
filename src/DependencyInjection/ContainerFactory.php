<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\DependencyInjection;

use Phar;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final readonly class ContainerFactory
{
    public const string COMPILED_CONTAINER_CLASS = 'CompiledQualityNotesContainer';
    public const string COMPILED_CONTAINER_NAMESPACE = 'Sebb\\QualityNotes\\DependencyInjection';

    public static function defaultCompiledPath(): string
    {
        return dirname(__DIR__, 2) . '/build/container.php';
    }

    public static function defaultConfigDir(): string
    {
        return dirname(__DIR__, 2) . '/config';
    }

    public static function createBuilder(?string $configDir = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            AsCommand::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag('console.command');
            },
        );
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $loader = new PhpFileLoader($container, new FileLocator($configDir ?? self::defaultConfigDir()));
        $loader->load('services.php');

        return $container;
    }

    public static function create(
        ?string $compiledContainerPath = null,
        string $compiledClassName = self::COMPILED_CONTAINER_CLASS,
    ): ContainerInterface {
        if ($compiledContainerPath !== null) {
            return self::loadCompiled($compiledContainerPath, $compiledClassName);
        }

        if (Phar::running() !== '' && is_file(self::defaultCompiledPath())) {
            return self::loadCompiled(self::defaultCompiledPath(), $compiledClassName);
        }

        $builder = self::createBuilder();
        $builder->compile();

        return $builder;
    }

    public static function dump(
        ?string $targetPath = null,
        string $className = self::COMPILED_CONTAINER_CLASS,
    ): string {
        $builder = self::createBuilder();
        $builder->compile();

        $dumper = new PhpDumper($builder);
        $dumped = $dumper->dump([
            'class' => $className,
            'namespace' => self::COMPILED_CONTAINER_NAMESPACE,
            'as_files' => false,
            'debug' => false,
        ]);

        if (!is_string($dumped)) {
            throw new RuntimeException('Failed to dump compiled DI container as a single PHP file.');
        }

        $path = $targetPath ?? self::defaultCompiledPath();
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Failed to create directory "%s" for compiled container.', $directory));
        }

        if (@file_put_contents($path, $dumped) === false) {
            throw new RuntimeException(sprintf('Failed to write compiled container to "%s".', $path));
        }

        return $path;
    }

    private static function loadCompiled(string $path, string $className): ContainerInterface
    {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Compiled container file "%s" does not exist.', $path));
        }

        $fqcn = self::COMPILED_CONTAINER_NAMESPACE . '\\' . $className;
        if (!class_exists($fqcn, false)) {
            require_once $path;
        }

        if (!is_a($fqcn, ContainerInterface::class, true)) {
            throw new RuntimeException(sprintf('Compiled container class "%s" must implement %s.', $fqcn, ContainerInterface::class));
        }

        return new $fqcn();
    }
}
