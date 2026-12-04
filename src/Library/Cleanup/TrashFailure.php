<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * Why a file could not be given a place in the trash, carried as a Result's failure reason.
 *
 * {@see TrashPathProvider} sets it, and {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}
 * reads it to keep a task's output when only the file's own trash folder failed.
 */
enum TrashFailure
{
    /** The trash root was there, and the folder under it that holds the file could not be created. */
    case FolderRefused;
}
