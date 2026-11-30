<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Serializer\QualitySerializer;

final readonly class JsonFormatter
{
    public function __construct(
        private QualitySerializer $serializer = new QualitySerializer(),
    ) {
    }

    public function format(CoverageDiff $diff): string
    {
        return $this->serializer->serializeDiff($diff);
    }
}
