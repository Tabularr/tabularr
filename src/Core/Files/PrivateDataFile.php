<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;

/**
 * Makes a database, its `-wal` and `-shm` files, or a backup readable by this app's account
 * alone, as mode 0600, whatever the process umask.
 *
 * A process started under umask 0022, such as a manual install or a container before its
 * entrypoint sets 0027, would otherwise leave the keys and tokens these files hold readable by
 * every account on the computer. SQLite gives a new
 * `-wal` and `-shm` the mode of their database, so a database set first carries the mode to
 * both. Windows keeps no such mode and is left alone. A refused change, such as on a share
 * that ignores modes, leaves the file as it was.
 */
final readonly class PrivateDataFile
{
    /** Read and write for the file's own account, nothing for its group or anyone else. */
    public const int MODE = 0600;

    private HostPlatform $platform;

    /** @var \Closure(string, int): bool */
    private \Closure $chmod;

    /** @param null|\Closure(string, int): bool $chmod changes a file's mode, and a test replaces it */
    public function __construct(?HostPlatform $platform = null, ?\Closure $chmod = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
        $this->chmod = $chmod ?? static fn(string $path, int $mode): bool => @chmod($path, $mode);
    }

    /** Sets an existing file to 0600 when it has another mode, and says whether it now has 0600. */
    public function restrict(string $path): bool
    {
        if (!$this->platform->isPosix() || $path === '' || !is_file($path)) {
            return false;
        }

        return !$this->wouldChange($path) || ($this->chmod)($path, self::MODE);
    }

    /** Whether {@see restrict()} would give an existing file another mode. */
    public function wouldChange(string $path): bool
    {
        if (!$this->platform->isPosix() || $path === '' || !is_file($path)) {
            return false;
        }
        clearstatcache(true, $path);
        $perms = @fileperms($path);

        return $perms === false || ($perms & 0777) !== self::MODE;
    }

    /**
     * Creates an empty 0600 file where nothing exists yet, for a writer that fills a file it
     * finds empty, such as `VACUUM INTO` or `copy()`, so no byte is written under another mode.
     * Says whether it made one, and makes none on Windows.
     */
    public function createEmpty(string $path): bool
    {
        if (!$this->platform->isPosix()) {
            return false;
        }

        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return $this->restrict($path);
    }

    /** Restricts a database file and whichever of its `-wal` and `-shm` files exist. */
    public function restrictDatabase(string $dbPath): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            $this->restrict($dbPath . $suffix);
        }
    }
}
