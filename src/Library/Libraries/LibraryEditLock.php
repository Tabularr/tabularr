<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\AppDataRoot;
use App\Core\Files\PrivateDataFile;

/**
 * Lets one edit of the libraries on Settings, Libraries run at a time, from the read of the
 * libraries it changes to the end of their save.
 *
 * An edit reads every library with its paths, changes one, and saves the whole list. Two edits
 * from two pages at the same moment would each save a list read before the other's save, so
 * the later save would put back what the earlier one changed, and both pages would still say
 * that their change was saved. Holding this lock across the read and the save makes the second
 * edit read the list the first one saved. It is an advisory `flock()` on a file in the runtime
 * directory, which the system releases when the holder dies, and which two threads of one
 * FrankenPHP worker take one after the other because each opens the file for itself.
 */
final readonly class LibraryEditLock
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::LIBRARY_EDIT_LOCK;

    public function __construct(private string $path) {}

    /** The lock in the runtime directory `$runtimeDir`. */
    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\') . '/' . self::FILE_NAME);
    }

    /** The lock in the runtime directory of the data root. */
    public static function atDefaultPath(): self
    {
        return self::in(AppDataRoot::runtimeDir());
    }

    /**
     * Runs `$work` while holding the lock, waiting first for an edit that holds it to end.
     *
     * A lock file that cannot be opened or locked runs the work unlocked, because a
     * permissions problem in the runtime directory is no reason to refuse every edit of the
     * libraries, and the save that follows reports a data root it cannot write.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function hold(\Closure $work): mixed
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

        $locked = flock($handle, LOCK_EX);
        try {
            return $work();
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }
}
