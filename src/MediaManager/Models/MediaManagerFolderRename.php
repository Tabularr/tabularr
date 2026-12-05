<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The suggested folder and the path update's state, with no folder for an unsupported kind.
 *
 * `suggestion` is what the media manager answered for the title, when it answered.
 * `newTitlePath` and `itemId` name the move a requested rename started, for
 * {@see \App\MediaManager\MediaManagerFolderRenamer::awaitTitleFolderMove()}. `managerId` is the
 * ID the media manager holds the title under, as `tvdb-81189`, when the request named it.
 */
final readonly class MediaManagerFolderRename
{
    public function __construct(
        public ?string $targetFolder,
        public MediaManagerFolderRenameState $state,
        public ?MediaManagerFolderSuggestion $suggestion = null,
        public string $newTitlePath = '',
        public int $itemId = 0,
        public string $managerId = '',
    ) {}
}
