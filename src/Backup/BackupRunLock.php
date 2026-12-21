<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;

/**
 * Tells a backup that runs from one whose run is gone, in any process.
 *
 * A backup holds a shared `flock()` on a file in the runtime directory from its row's insert to
 * its last update, so backups run side by side. The system releases it when the holder dies, by
 * a kill, a service stop, or an upgrade. A settle takes it exclusively and only without waiting,
 * so it runs only when no backup holds it, and every `creating` row it then finds was left by a
 * run that is gone. See {@see StoppedBackups}.
 */
final readonly class BackupRunLock
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::BACKUP_RUN_LOCK;

    public function __construct(private string $path) {}

    /** The lock in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /**
     * Runs a backup's `$work` while holding the lock shared, waiting for a settle to end.
     *
     * A lock file that cannot be opened runs the work unheld, because a permissions problem in
     * the runtime directory is no reason to have no backup. No settle runs then either, since
     * it cannot open the file.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function whileRunning(\Closure $work): mixed
    {
        $handle = $this->open();
        if ($handle === null) {
            return $work();
        }

        try {
            flock($handle, LOCK_SH);

            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Runs `$work` when no backup runs, and returns null without running it when one does.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T|null
     */
    public function whenNoneRuns(\Closure $work): mixed
    {
        $handle = $this->open();
        if ($handle === null) {
            return null;
        }

        try {
            return flock($handle, LOCK_EX | LOCK_NB) ? $work() : null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource|null */
    private function open()
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        (new PrivateDataFile())->createEmpty($this->path);
        $handle = @fopen($this->path, 'ce');

        return $handle === false ? null : $handle;
    }
}
