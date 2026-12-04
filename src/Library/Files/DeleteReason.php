<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The canonical constants for media_files.deleted_reason values.
 *
 * A new call site references these constants rather than a string literal.
 */
final class DeleteReason
{
    /** The library was deleted entirely, so all its paths are gone. */
    public const string LIBRARY_DELETED = 'library_deleted';

    /** A single library path was removed from a still-active library. */
    public const string LIBRARY_PATH_DELETED = 'library_path_deleted';

    // The reasons that predate these constants.

    /** File no longer exists on disk. */
    public const string MISSING = 'missing';

    /** The file was renamed, keeping its directory and changing its filename. */
    public const string RENAMED = 'renamed';

    /** File was moved to a different directory. */
    public const string MOVED = 'moved';

    /** A file change was rolled back, so the replacement was soft-deleted. */
    public const string ROLLED_BACK = 'rolled_back';

    /** Duplicate live-path row was soft-deleted during deduplication. */
    public const string DUPLICATE_LIVE_PATH = 'duplicate_live_path';

    /** A file that had been missing was found again and restored. */
    public const string RESTORED_FROM_MISSING = 'restored_from_missing';

    /** File was trashed via batch processor. */
    public const string TRASHED = 'trashed';

    /** The folder was trashed, so every file in it was soft-deleted. */
    public const string FOLDER_TRASHED = 'folder_trashed';

    /** The file was processed, by a conversion or a clean, and the original was replaced. */
    public const string PROCESSED = 'processed';

    /**
     * The source file was consumed by producing independent successors, as a multi-episode
     * file split into per-episode files is. The source has no single successor row, because its
     * content lives on in several new independent items, so it differs from MOVED and RENAMED,
     * which are one forward hop, and from TRASHED, which has no successor at all.
     */
    public const string CONSUMED = 'consumed';

    /**
     * The file's content went into one file with the title's other parts. It has no successor
     * row of its own, because the joined file is the new version of part 1.
     */
    public const string JOINED = 'joined';

    /** A media manager upgrade replaced a file the app installed under a new name. */
    public const string MEDIA_MANAGER_UPGRADED = 'media_manager_upgraded';

    /** A browser upload overwrote the file under the same name, and the upload has its own row. */
    public const string UPLOAD_REPLACED = 'upload_replaced';

    /**
     * The file changed at its own path outside the app, so its size or modification time no
     * longer matches the row. The scan's new row at the same path is the next version.
     */
    public const string CHANGED = 'changed';

    /**
     * A scan hid the file because an exclusion rule now covers it, while it is still on disk.
     * A person wrote the rule, so the Bulk Delete Guard, which counts only the files that went
     * missing, leaves these files out. Removing the rule brings the row back on the next scan.
     */
    public const string EXCLUDED = 'excluded';

    /**
     * A stored reason as a short phrase a reader can use, or null for free text outside these
     * constants. File History and List Library File History both read it.
     */
    public static function phrase(string $reason): ?string
    {
        return match (strtolower(trim($reason))) {
            self::PROCESSED              => 'Rewritten by a task',
            self::UPLOAD_REPLACED        => 'Replaced by an upload',
            self::CHANGED                => 'Changed on disk',
            self::CONSUMED               => 'Split into separate files',
            self::JOINED                 => 'Joined into one file',
            self::MOVED                  => 'Moved to another folder',
            self::RENAMED                => 'Renamed in its folder',
            self::MISSING                => 'Gone from disk',
            self::RESTORED_FROM_MISSING  => 'Found again after going missing',
            self::ROLLED_BACK            => 'Change rolled back',
            self::MEDIA_MANAGER_UPGRADED => 'Upgraded by a media manager',
            self::TRASHED                => 'Moved to trash by a task',
            self::FOLDER_TRASHED         => 'Folder moved to trash',
            self::DUPLICATE_LIVE_PATH    => 'Duplicate row removed',
            self::LIBRARY_DELETED        => 'Library deleted',
            self::LIBRARY_PATH_DELETED   => 'Library path removed',
            self::EXCLUDED               => 'Hidden by an exclusion rule',
            default                      => null,
        };
    }
}
