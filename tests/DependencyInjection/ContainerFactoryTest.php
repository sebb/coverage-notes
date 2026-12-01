<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sebb\QualityNotes\ApplicationFactory;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Sebb\QualityNotes\Git\GitNotesStorageFactory;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use stdClass;
use Symfony\Component\Console\Command\LazyCommand;

final class ContainerFactoryTest extends TestCase
{
    public function testInMemoryContainerWiresAllLazyCommands(): void
    {
        self::assertStringEndsWith('/build/container.php', ContainerFactory::defaultCompiledPath());

        $container = ContainerFactory::create();
        $application = ApplicationFactory::create('1.2.3', $container);

        self::assertSame('1.2.3', $application->getVersion());

        foreach (['record', 'compare', 'history', 'backfill', 'ci'] as $commandName) {
            self::assertTrue($application->has($commandName));
            $command = $application->find($commandName);
            self::assertInstanceOf(LazyCommand::class, $command);
            self::assertSame($commandName, $command->getCommand()->getName());
        }
    }

    public function testDumpedContainerLoadsWithoutRepoPathsAndWiresAllCommands(): void
    {
        $uniqueClassName = 'TestCompiledContainer_' . bin2hex(random_bytes(8));
        $tempFile = sys_get_temp_dir() . '/quality-notes-container-' . bin2hex(random_bytes(8)) . '.php';
        $repoRoot = dirname(__DIR__, 2);

        try {
            $dumpedPath = ContainerFactory::dump($tempFile, $uniqueClassName);
            self::assertSame($tempFile, $dumpedPath);
            self::assertFileExists($tempFile);

            $contents = file_get_contents($tempFile);
            self::assertIsString($contents);
            self::assertStringNotContainsString($repoRoot, $contents);

            $compiled = ContainerFactory::create($tempFile, $uniqueClassName);
            $application = ApplicationFactory::create('1.2.3', $compiled);

            foreach (['record', 'compare', 'history', 'backfill', 'ci'] as $commandName) {
                $command = $application->find($commandName);
                self::assertInstanceOf(LazyCommand::class, $command);
                self::assertSame($commandName, $command->getCommand()->getName());
            }
        } finally {
            @unlink($tempFile);
        }
    }

    public function testCreateThrowsWhenCompiledContainerFileDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        ContainerFactory::create('/nonexistent/path/quality-notes-container.php');
    }

    public function testCreateThrowsWhenCompiledClassDoesNotImplementContainerInterface(): void
    {
        $uniqueClassName = 'InvalidCompiledContainer_' . bin2hex(random_bytes(8));
        $tempFile = sys_get_temp_dir() . '/quality-notes-invalid-container-' . bin2hex(random_bytes(8)) . '.php';
        file_put_contents(
            $tempFile,
            sprintf("<?php\nnamespace %s;\nfinal class %s {}\n", ContainerFactory::COMPILED_CONTAINER_NAMESPACE, $uniqueClassName),
        );

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('must implement');

            ContainerFactory::create($tempFile, $uniqueClassName);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testApplicationFactoryThrowsWhenCommandLoaderIsInvalid(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new stdClass();
            }

            public function has(string $id): bool
            {
                return $id === 'console.command_loader';
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CommandLoaderInterface');

        ApplicationFactory::create('1.0.0', $container);
    }

    public function testDumpThrowsWhenTargetDirectoryCannotBeCreated(): void
    {
        $regularFile = sys_get_temp_dir() . '/quality-notes-file-' . bin2hex(random_bytes(8));
        file_put_contents($regularFile, 'not a directory');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Failed to create directory');

            ContainerFactory::dump($regularFile . '/nested/container.php');
        } finally {
            @unlink($regularFile);
        }
    }

    public function testDumpThrowsWhenTargetFileCannotBeWritten(): void
    {
        $directory = sys_get_temp_dir() . '/quality-notes-dir-' . bin2hex(random_bytes(8));
        mkdir($directory, 0777, true);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Failed to write compiled container');

            ContainerFactory::dump($directory);
        } finally {
            @rmdir($directory);
        }
    }

    public function testGitNotesStorageFactoryCreatesStorage(): void
    {
        $factory = new GitNotesStorageFactory(QualitySerializer::createDefault());
        $storage = $factory->create();

        self::assertNotEmpty($storage->getRepositoryRoot());
    }
}
