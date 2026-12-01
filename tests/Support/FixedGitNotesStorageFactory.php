<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;

final readonly class FixedGitNotesStorageFactory implements GitNotesStorageFactoryInterface
{
    public function __construct(
        private GitNotesStorage $storage,
    ) {
    }

    public function create(?string $workingDirectory = null): GitNotesStorage
    {
        return $this->storage;
    }
}
