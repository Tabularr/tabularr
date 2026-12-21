<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;

/**
 * Lets one restore, or the Cancel of one, run at a time.
 *
 * Two restores at once would share the files that record a swap, and a Cancel beside one that
 * parks would take its settings. It is an advisory `flock()` on a file in the runtime directory,
 * which the system releases when the holder dies.
 */
final readonly class RestoreLock
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::RESTORE_LOCK;

    public function __construct(private string $path) {}

    /** The lock in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /**
     * Runs `$work` while holding the lock, or `$busy` when another process or thread holds it.
     *
     * A lock file that cannot be opened runs the work, because a permissions problem in the
     * runtime directory is no reason to have no restore.
     *
     * @template T
     * @param \Closure(): T $work
     * @param \Closure(): T $busy
     * @return T
     */
    public function run(\Closure $work, \Closure $busy): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        (new PrivateDataFile())->createEmpty($this->path);
        $handle = @fopen($this->path, 'ce');
        if ($handle === false) {
            return $work();
        }

        try {
            return flock($handle, LOCK_EX | LOCK_NB) ? $work() : $busy();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
