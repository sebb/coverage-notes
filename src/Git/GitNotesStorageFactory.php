<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use Sebb\QualityNotes\Serializer\QualitySerializer;

final readonly class GitNotesStorageFactory implements GitNotesStorageFactoryInterface
{
    public function __construct(
        private QualitySerializer $serializer,
    ) {
    }

    public function create(?string $workingDirectory = null): GitNotesStorage
    {
        return new GitNotesStorage($this->serializer, $workingDirectory);
    }
}
