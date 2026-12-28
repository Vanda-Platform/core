<?php

declare(strict_types=1);

namespace Vanda\Attachments;

use RuntimeException;

/**
 * The link asked for already opens another file, which may be replaced once the user agrees
 * (see Upload::editableLink()). Nothing has been changed yet.
 */
final class LinkTaken extends RuntimeException
{
    public function __construct(public readonly string $link, public readonly Attachment $holder)
    {
        parent::__construct(__('vanda::upload.link_replace', ['name' => $holder->original_name]));
    }

    /**
     * What the "File details" window asks about: `holder` goes back as the answer.
     *
     * @return array{link: string, holder: int, message: string}
     */
    public function toArray(): array
    {
        return ['link' => $this->link, 'holder' => $this->holder->id, 'message' => $this->getMessage()];
    }
}
