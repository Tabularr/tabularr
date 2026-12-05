<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * A lock {@see FolderCountLock::hold()} took, which the holder releases once its work ends. It is
 * released when it is destroyed as well, so a request that ends before its work, by a failure or
 * an answer it never sent, lets the other worker go on.
 */
final class HeldFolderCountLock
{
    /** @var resource|null */
    private $handle;

    /**
     * @param resource $handle the open lock file
     * @param bool $locked whether the lock was taken, or the time limit passed first
     */
    public function __construct($handle, public readonly bool $locked)
    {
        $this->handle = $handle;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        if ($this->locked) {
            flock($this->handle, LOCK_UN);
        }
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
