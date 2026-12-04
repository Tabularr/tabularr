<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

use App\MediaManager\Models\MediaManagerFolderSuggestion;

/**
 * What Find Renamed Title Folders and Rename Title Folders to Match Media Manager tell the user about a folder whose own id
 * names a live title other than the one its media manager holds.
 *
 * The ids alone cannot tell a wrong title in the media manager from a mistyped id in the folder
 * name. The notice calls the folder right, and gives the fix in the media manager, only when the
 * folder's name names the title its id answers and not the held title. Otherwise it names both
 * titles and asks the user to check which is right.
 */
final class WrongTitleHeldNotice
{
    /** The statement, as `Main holds The Romance (2021), tvdb-438923, and the folder names Romance (2002), tvdb-475104`. */
    public static function summary(MediaManagerFolderSuggestion $suggestion, string $manager): string
    {
        return sprintf(
            '%s holds %s, %s-%s, and the folder names %s, %s-%s',
            $manager,
            $suggestion->heldTitle === '' ? 'another title' : $suggestion->heldTitle,
            $suggestion->idType,
            $suggestion->managerId,
            $suggestion->folderIdTitle ?? '',
            $suggestion->idType,
            $suggestion->folderId,
        );
    }

    /**
     * Whether the folder's name names the title its id answers and not the title the media
     * manager holds, so the folder is right and the media manager is wrong.
     */
    public static function folderIsRight(MediaManagerFolderSuggestion $suggestion): bool
    {
        if ($suggestion->folderIdTitle === null || !TitleFolderComparer::namesTitle($suggestion->currentFolder, $suggestion->folderIdTitle)) {
            return false;
        }

        return $suggestion->heldTitle === '' || !TitleFolderComparer::namesTitle($suggestion->currentFolder, $suggestion->heldTitle);
    }

    /**
     * How to fix it. A folder that is right gets the fix in the media manager, with the search
     * that finds the folder's title. Any other folder gets both titles to check.
     */
    public static function fix(MediaManagerFolderSuggestion $suggestion, string $manager): string
    {
        $entity = $suggestion->idType === 'tmdb' ? 'movie' : 'series';
        if (!self::folderIsRight($suggestion)) {
            return sprintf(
                'The folder name does not settle which %s is right. Check whether it holds %s or %s, then correct the %s in %s or the ID in the folder name.',
                $entity,
                $suggestion->folderIdTitle ?? '',
                $suggestion->heldTitle === '' ? 'the title ' . $manager . ' holds' : $suggestion->heldTitle,
                $entity,
                $manager,
            );
        }

        return sprintf(
            'The folder is right and %s holds the wrong %s. In %s, remove the %s without deleting its files, then add it again by searching %s:%s.',
            $manager,
            $entity,
            $manager,
            $entity,
            $suggestion->idType,
            $suggestion->folderId,
        );
    }
}
