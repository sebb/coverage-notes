<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

interface CommentPublisherInterface
{
    public const string MARKER = '<!-- quality-notes-report -->';

    public function publish(CiContext $context, string $markdownReport): CommentAction;
}
