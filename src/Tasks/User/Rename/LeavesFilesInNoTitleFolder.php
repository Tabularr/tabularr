<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Library\Paths\TitleFolderPlace;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reasons a task that works on title folders gives a file that sits in no title folder, which
 * it leaves as it is in a dry run and a real run alike, because it has no folder to rename,
 * move, or compare.
 */
trait LeavesFilesInNoTitleFolder
{
    #[SkipReason(when: 'The file sits directly in a library\'s folder rather than in a title folder of its own, so it has no title folder.', blocked: true)]
    private const string IN_LIBRARY_FOLDER = 'The file sits directly in the library\'s folder, in no title folder';

    #[SkipReason(when: 'The file sits in a folder of a library above the level of its title folders, as in a library whose title folders are two levels down, so it has no title folder.', blocked: true)]
    private const string ABOVE_TITLE_FOLDERS = 'The file sits in a folder of the library above its title folders, in no title folder';

    #[SkipReason(when: 'No library holds the file, so it has no title folder.', blocked: true)]
    private const string OUTSIDE_LIBRARIES = 'The file is in no library, so it has no title folder';

    /** The reason a file in no title folder is left, or null for a file inside a title folder. */
    private static function noTitleFolder(TitleFolderPlace $place): ?TaskSkip
    {
        return match ($place) {
            TitleFolderPlace::InTitleFolder     => null,
            TitleFolderPlace::InLibraryFolder   => TaskSkip::of(self::IN_LIBRARY_FOLDER),
            TitleFolderPlace::AboveTitleFolders => TaskSkip::of(self::ABOVE_TITLE_FOLDERS),
            TitleFolderPlace::OutsideLibraries  => TaskSkip::of(self::OUTSIDE_LIBRARIES),
        };
    }
}
