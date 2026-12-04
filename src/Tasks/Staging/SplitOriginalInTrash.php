<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Results\OutputKind;

/**
 * Which entry of a staged split names where its original goes in the trash, which a stopped
 * install may already have moved it to.
 *
 * A split's install sends the original to the trash before it books the parts, so a run stopped
 * between the two leaves the original at that trash path and nothing at its library path until
 * Accept or Reject. Accept finishes the install from there, and Play on the Staged Files page
 * plays the copy there, as the trash page plays a trashed version. This class reads no disk, so
 * each caller asks the disk in its own way: the task directly, and a page through the guard that
 * answers for a silent share. See docs/FILE_RESTORE.md "A split stopped while it installs".
 */
final class SplitOriginalInTrash
{
    /**
     * The index in `$staged->files` of the entry that sends a split's original to the trash, or
     * null when the row holds no part or names no such entry.
     */
    public static function archiveIndexOf(StagedOutput $staged): ?int
    {
        if (!array_any($staged->files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part)) {
            return null;
        }
        foreach ($staged->files as $index => $file) {
            if ($file->role === StagedFileRole::Archive
                && ($file->kind ?? OutputKind::Trash) === OutputKind::Trash
                && PathNormalizer::equalsOnDisk($file->tempPath, $staged->sourcePath)) {
                return $index;
            }
        }

        return null;
    }
}
