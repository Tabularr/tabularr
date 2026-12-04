<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * What the user chose in the sync preview for one remote tag. TITLE_TAG_SYNC.md "Preview and
 * application" lists the choices.
 *
 * `$label` renames the tag a sync creates, `$tagId` links the remote tag to a tag here, and
 * `$import` imports a remote tag a filter leaves out. A label and a tag are never both set.
 */
final readonly class TagSyncChoice
{
    public function __construct(
        public string $remoteKey,
        public ?string $label,
        public ?int $tagId,
        public bool $import,
    ) {}
}
