<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;

/**
 * Makes one process at a time move a database file aside while the start is held.
 *
 * The recovery page, bin/restore-backup.php and a start that sets a damaged runtime.db aside
 * each decide from a look at the file and then move it. Two of them at once would act on the
 * same look, so the second could move aside the file the first just put in place. Each holder
 * looks at the file again inside the lock. It is an advisory `flock()` on a file in the
 * runtime directory, which the OS releases when the holder dies.
 */
final readonly class DatabaseRecoveryLock
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::DATABASE_RECOVERY_LOCK;

    public function __construct(private string $path) {}

    /** The lock in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /**
     * Runs `$work` while holding the lock, waiting for any other holder.
     *
     * A lock file that cannot be opened runs the work unlocked, because the look inside
     * `$work` still guards it, and refusing would turn a permissions problem into no recovery.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $handle = @fopen($this->path, 'c');
        if ($handle === false) {
            return $work();
        }

        try {
            flock($handle, LOCK_EX);

            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
