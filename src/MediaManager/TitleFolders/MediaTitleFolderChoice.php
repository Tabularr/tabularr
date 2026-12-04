<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

use App\Core\Utils\RowCast;

/**
 * A row of `media_title_folder_choices`: a title folder whose name the user keeps on purpose.
 *
 * `managerId` is the id the media manager held when the name was kept, as `tvdb-81189`, and is
 * empty for a title no media manager holds.
 */
final readonly class MediaTitleFolderChoice
{
    public function __construct(
        public int    $mediaTitleId,
        public string $folderName,
        public string $managerId,
        public string $keptAt,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            mediaTitleId: RowCast::int($row['media_title_id'] ?? null),
            folderName  : RowCast::string($row['folder_name'] ?? null),
            managerId   : RowCast::string($row['manager_id'] ?? null),
            keptAt      : RowCast::string($row['kept_at'] ?? null),
        );
    }

    /**
     * Whether the mark hides the comparison: the folder still has the kept name, the media
     * manager holds the same id, and no difference is about the id.
     */
    public function hides(TitleFolderComparison $comparison): bool
    {
        return $comparison->currentFolder === $this->folderName
            && $comparison->managerId === $this->managerId
            && !$comparison->hasIdKind();
    }
}
