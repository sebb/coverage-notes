<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

interface GitNotesStorageFactoryInterface
{
    public function create(?string $workingDirectory = null): GitNotesStorage;
}
