<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * The tag here one imported or restored app tag landed on, which the page names after the
 * action. `$resolution` is null when the user chose the tag with Link to.
 */
final readonly class TagReviewLanding
{
    private function __construct(
        public string $connectionName,
        public string $remoteName,
        public int $tagId,
        public string $tagLabel,
        public ?TagSyncResolution $resolution,
        public ?string $linkedConnectionName,
        public bool $restoredTag,
    ) {}

    /** A row that landed where the sync plan resolved it. */
    public static function planned(string $connectionName, TagSyncPlanRow $row, int $tagId): self
    {
        return new self(
            $connectionName,
            $row->remoteName,
            $tagId,
            $row->tagLabel ?? $row->remoteName,
            $row->resolution?->resolution,
            $row->resolution?->linkedConnectionName,
            $row->resolution?->restoresTag === true,
        );
    }

    /** A row the user linked to a tag of their choice. */
    public static function chosen(string $connectionName, string $remoteName, int $tagId, string $tagLabel): self
    {
        return new self($connectionName, $remoteName, $tagId, $tagLabel, null, null, false);
    }
}
