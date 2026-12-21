<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppDataRoot;

/**
 * Lets one check at a time decide which folders {@see ChangedFolderScan} queues, so two tabs
 * that find the same file never queue its folder twice.
 *
 * It is an advisory `flock()` on a file in the runtime directory, held from the read of the
 * queue to the new job's row, and the OS releases it when the holder dies. A waiting check has
 * already answered its client, so it waits for as long as the holder's write takes.
 */
class ChangedFolderScanLock
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::CHANGED_FOLDER_SCAN_LOCK;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * Runs `$work` while holding the lock, waiting for any other holder. A lock file that cannot
     * be opened runs the work unlocked, because a folder queued twice costs one scan and a folder
     * never queued leaves its files marked.
     *
     * @param \Closure(): void $work
     */
    public function run(\Closure $work): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            $work();

            return;
        }

        try {
            flock($handle, LOCK_EX);
            $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
