<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The folder name a media manager suggests for a title, beside what it holds for the title.
 *
 * `suggestedFolder` is null for a kind of title the media manager keeps no folder format for,
 * and for an item whose provider no longer answers its id. `managerId` is the provider id the
 * media manager holds, of type `idType`, such as `tvdb` or `tmdb`, and `heldTitle` is its title
 * and year. `goneAtSource` says the media manager marks the item deleted at the provider.
 * `replacementId` is the id a lookup by `managerId` answered instead, when the provider has
 * moved the item to another id.
 *
 * `folderId` is the folder name's own id of type `idType`, empty when it has none.
 * `folderIdTitle` is the title and year a lookup by `folderId` answered under that same id,
 * set only when that is a live title other than the one the media manager holds. The folder
 * is then right and the media manager holds the wrong title, so no folder rename fixes it.
 *
 * `managerTitle` is the title the media manager holds without its year, which says where a
 * title that holds braces ends in the suggested name.
 */
final readonly class MediaManagerFolderSuggestion
{
    public function __construct(
        public string  $currentFolder,
        public ?string $suggestedFolder,
        public bool    $supported,
        public string  $idType = '',
        public string  $managerId = '',
        public bool    $goneAtSource = false,
        public ?string $replacementId = null,
        public string  $heldTitle = '',
        public string  $folderId = '',
        public ?string $folderIdTitle = null,
        public string  $managerTitle = '',
    ) {}

    /** The answer for a kind of title the media manager does not rename. */
    public static function unsupported(string $currentFolder): self
    {
        return new self($currentFolder, null, false);
    }

    /** Whether the folder's own id names a live title other than the one the media manager holds. */
    public function holdsAnotherTitle(): bool
    {
        return $this->folderIdTitle !== null;
    }
}
