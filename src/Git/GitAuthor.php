<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

final readonly class GitAuthor
{
    public function __construct(
        public string $name,
        public string $email,
    ) {
    }
}
