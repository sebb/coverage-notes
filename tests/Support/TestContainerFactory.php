<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

use Psr\Container\ContainerInterface;
use ReflectionClass;
use Sebb\QualityNotes\ApplicationFactory;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Definition;

final readonly class TestContainerFactory
{
    /**
     * @param array<string, object> $overrides
     */
    public static function create(array $overrides = []): ContainerInterface
    {
        $builder = ContainerFactory::createBuilder();

        foreach ($overrides as $id => $instance) {
            if ($builder->hasAlias($id)) {
                $builder->removeAlias($id);
            }

            $definition = (new Definition($instance::class))
                ->setSynthetic(true)
                ->setPublic(true)
                ->setAutoconfigured(false);

            if ($instance instanceof CommentPublisherInterface && is_a($id, CommentPublisherInterface::class, true)) {
                $attributes = (new ReflectionClass($id))->getAttributes(AsTaggedItem::class);
                $tagAttributes = [];
                if ($attributes !== []) {
                    $index = $attributes[0]->newInstance()->index;
                    if ($index !== null) {
                        $tagAttributes['key'] = $index;
                    }
                }
                $definition->addTag('quality_notes.comment_publisher', $tagAttributes);
            }

            $builder->setDefinition($id, $definition);
        }

        $builder->compile();

        foreach ($overrides as $id => $instance) {
            $builder->set($id, $instance);
        }

        return $builder;
    }

    /**
     * @param array<string, object> $overrides
     */
    public static function createCommandTester(
        string $commandName,
        ?GitNotesStorage $storage = null,
        array $overrides = [],
    ): CommandTester {
        if ($storage !== null) {
            $overrides[GitNotesStorageFactoryInterface::class] = new FixedGitNotesStorageFactory($storage);
        }

        $application = ApplicationFactory::create('test', self::create($overrides));

        return new CommandTester($application->find($commandName));
    }

    public static function createStorage(?string $workingDirectory = null): GitNotesStorage
    {
        return new GitNotesStorage(QualitySerializer::createDefault(), $workingDirectory);
    }
}
