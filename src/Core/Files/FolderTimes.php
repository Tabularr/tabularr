<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

/**
 * Sets the modified time of a folder and of every folder inside it to now, and changes no file.
 *
 * A folder renamed whole keeps its modified time, and Plex reads the subtitle files beside the
 * videos of a folder again only when that time is newer than the one it stored: after a plain scan
 * of a renamed folder it moves each video to its new path and keeps each external subtitle at the
 * old one, where it answers 404 (Plex 1.43.6.11212, 2026-12-16). A folder link is set and not
 * followed, so a folder outside the one given is never touched.
 */
class FolderTimes
{
    /**
     * Sets the times. A folder that refuses is a failure that names the first such folder and how
     * many refused, after every other folder was set.
     *
     * @return Result<int> how many folders were set
     */
    public function setToNow(string $folder): Result
    {
        $root = WindowsLongPath::forPhp($folder);
        if (!is_dir($root)) {
            return Result::fileNotFoundFailure('The folder ' . LogText::path($folder) . ' is not there, so its modified time was not set.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $now = time();
        $folders = [$root];
        $unread = null;
        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($entries as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isDir() && !$entry->isLink()) {
                    $folders[] = $entry->getPathname();
                }
            }
        } catch (UnexpectedValueException $e) {
            // The folders read so far are set, and the failure names the folder that could not be read.
            $unread = Result::fileSystemFailure(sprintf(
                'The modified time of the folders inside %s was set only as far as they could be read: %s.',
                LogText::path($folder),
                $e->getMessage(),
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $set = 0;
        $refused = [];
        foreach ($folders as $one) {
            if (@touch($one, $now)) {
                $set++;
            } else {
                $refused[] = $one;
            }
            clearstatcache(true, $one);
        }
        if ($refused !== []) {
            return Result::fileSystemFailure(sprintf(
                'The modified time of %s was not set%s, because the folder did not allow it.',
                LogText::path(WindowsLongPath::fromPhp($refused[0])),
                count($refused) > 1 ? ' (and of ' . (count($refused) - 1) . ' more folders in it)' : '',
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        if ($unread !== null) {
            return $unread;
        }

        return Result::successWithInt($set, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
