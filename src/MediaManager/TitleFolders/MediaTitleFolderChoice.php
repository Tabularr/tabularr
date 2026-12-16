<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

use App\Core\Utils\RowCast;

/**
 * A row of `media_title_folder_choices`: a title folder whose name the user keeps on purpose.
 *
 * `managerId` is the id the media manager held when the name was kept, as `tvdb-81189`, and is
 * empty for a title no media manager holds. `reason` is empty for a name the user kept in Find
 * Renamed Title Folders, {@see REASON_SHORTENED} for a name Shorten Long Paths for Windows gave
 * the folder so that its files fit a Windows path, and one of the other reasons for a name the
 * options of a task that renames title folders gave it, which {@see givenByOptions()} names.
 */
final readonly class MediaTitleFolderChoice
{
    /** The reason of a name Shorten Long Paths for Windows gave the folder. */
    public const string REASON_SHORTENED = 'shortened';

    /** The reason of a name Replace Special Characters changed. */
    public const string REASON_CHARACTERS = 'characters';

    /** The reason of a name Shorten Long Titles changed. */
    public const string REASON_TITLE_LENGTH = 'title_length';

    /** The reason of a name both options changed. */
    public const string REASON_CHARACTERS_AND_LENGTH = 'characters_and_title_length';

    public function __construct(
        public int    $mediaTitleId,
        public string $folderName,
        public string $managerId,
        public string $keptAt,
        public string $reason = '',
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
            reason      : RowCast::string($row['reason'] ?? null),
        );
    }

    /** Whether Shorten Long Paths for Windows gave the folder this name, rather than the user keeping it. */
    public function isShortened(): bool
    {
        return $this->reason === self::REASON_SHORTENED;
    }

    /**
     * The options of Rename Title Folders to Match Media Manager and Rename Title Folders from
     * Template that gave the folder this name, as a person reads them, or null when no option did.
     */
    public function givenByOptions(): ?string
    {
        return self::optionsOf($this->reason);
    }

    /** {@see givenByOptions()} for a stored reason, which a title's history keeps without the rest of the row. */
    public static function optionsOf(string $reason): ?string
    {
        return match ($reason) {
            self::REASON_CHARACTERS            => 'Replace Special Characters',
            self::REASON_TITLE_LENGTH          => 'Shorten Long Titles',
            self::REASON_CHARACTERS_AND_LENGTH => 'Replace Special Characters and Shorten Long Titles',
            default                            => null,
        };
    }

    /** Whether the name a stored reason stands for has its title cut by Shorten Long Titles. */
    public static function cutsTheTitle(string $reason): bool
    {
        return $reason === self::REASON_TITLE_LENGTH || $reason === self::REASON_CHARACTERS_AND_LENGTH;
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
