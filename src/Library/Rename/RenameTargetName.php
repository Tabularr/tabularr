<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Whether a computed rename target leaves the file without a name.
 *
 * A target that starts with a dot when the current name does not has lost its stem, as
 * `.mkv` or `.Name.mkv` from `Film.Name.mkv`, and on Linux it also hides the file. A dotfile
 * stays a dotfile and never becomes one. `RenameFiles` skips such a file, and the preview and
 * the optimistic names apply the same rule. `web/assets/js/app/rename-rules.js` mirrors it.
 */
final class RenameTargetName
{
    /** The skip reason the worker logs and the preview shows. */
    public const string NO_NAME_REASON = 'the rename would leave the file with no name';

    /** The skip reason for direct edits that empty the editable part. */
    public const string EMPTIED_REASON = 'the edits would leave the file with no name';

    /** The skip reason for a new name the Long Name Handling mode refuses, which the preview also shows. */
    public const string TOO_LONG_REASON = 'the new name is too long';

    public static function leavesNoName(string $newName, string $currentName): bool
    {
        return str_starts_with($newName, '.') && !str_starts_with($currentName, '.');
    }
}
