<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('quality_notes.comment_publisher')]
interface CommentPublisherInterface
{
    public const string MARKER = '<!-- quality-notes-report -->';

    public function publish(CiContext $context, string $markdownReport): CommentAction;
}
