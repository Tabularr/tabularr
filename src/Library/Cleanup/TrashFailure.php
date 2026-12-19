<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * Why a file could not be given a place in the trash, carried as a Result's failure reason.
 *
 * {@see TrashPathProvider} sets it, and {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}
 * reads it to keep a task's output when only the file's own trash folder failed. FileInstaller
 * sets {@see self::CopyRefused} on an install in place the trash refused, which Accept Staged
 * Output reads to say that the trash refused.
 */
enum TrashFailure
{
    /** The trash root was there, and the folder under it that holds the file could not be created. */
    case FolderRefused;

    /**
     * The trash could not take the copy of an original an install in place keeps there: its folder
     * could not be written, its disk had no room for the copy, or the copy failed.
     */
    case CopyRefused;

    /**
     * The trash disk had no room for a copy, which the copy asks before any folder is made for it
     * or the copy is recorded, so a caller that keeps a copy only as a courtesy leaves it out and
     * goes on.
     */
    case NoRoom;
}
