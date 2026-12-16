<?php

declare(strict_types=1);

namespace App\Library\Files;

/** The canonical constants for `task_trash_copies.role`, saying what a backup copy holds. */
final class TrashCopyRole
{
    /** A superseded version older than `media_file_trash_entries`, which only R38 and adoption write. */
    public const string ORIGINAL = 'original';

    /** A subtitle track a task took out of a container, as it was before any change. */
    public const string EXTRACTED_SUBTITLE = 'extracted_subtitle';

    /** A subtitle track after cleaning. */
    public const string CLEANED_SUBTITLE = 'cleaned_subtitle';

    /** A subtitle track after converting to another format. */
    public const string CONVERTED_SUBTITLE = 'converted_subtitle';

    /** A sidecar as it was before a task rewrote it, or an embedded track's first copy. */
    public const string ORIGINAL_SUBTITLE = 'original_subtitle';

    /** An audio track a task repaired. */
    public const string FIXED_AUDIO = 'fixed_audio';

    /** A file that stood where an install or a restore needed to write. */
    public const string REPLACED = 'replaced';

    /** A staged output Reject turned down. */
    public const string REJECTED = 'rejected';

    /** An output a task wrote and refused, because it failed the task's own checks. */
    public const string FAILED_OUTPUT = 'failed_output';

    /** A file a task moved to the trash that the library did not list, recorded after the task ended. */
    public const string TRASHED = 'trashed';

    /**
     * A file with no row of its own, such as an NFO file, that a task moved to the trash with the
     * video or audio file it belongs to, whose restore puts it back.
     */
    public const string TRASHED_WITH = 'trashed_with';

    /** A copy a move into the trash left when its task ended first, while the file stayed in place. */
    public const string UNFINISHED = 'unfinished';

    /** A file found in the trash with no record, recorded when a person chose to keep it. */
    public const string FOUND = 'found';

    /** Whether the copy is a file moved aside so another file could take its name. */
    public static function isSetAside(string $role): bool
    {
        return $role === self::REPLACED;
    }

    /** Whether the copy holds a subtitle, which Restore can save beside its video. */
    public static function isSubtitle(string $role): bool
    {
        return in_array($role, [self::EXTRACTED_SUBTITLE, self::CLEANED_SUBTITLE, self::CONVERTED_SUBTITLE, self::ORIGINAL_SUBTITLE], true);
    }

    private function __construct() {}
}
