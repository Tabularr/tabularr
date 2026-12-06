<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Utils\MonotonicClock;

/**
 * Waits until this host sees a rename that another host made.
 *
 * A network client answers for a name from its own cache, and `clearstatcache()` empties
 * PHP's cache and nothing else. Each probe opens the parent directory first, because an NFS
 * client asks the server for a directory again when it is opened and drops the names it
 * cached inside a directory that changed. Measured 2026-10-09 over NFS 4.2 from Linux, with
 * the rename made on another guest: with the directory opened the rename showed on the first
 * probe in three runs out of three, and without it the old name answered for 12.8 to 14.5 s,
 * and for 58 s after a Sonarr rename. The loop stays for a client that caches longer.
 */
class RemoteRenameWait
{
    /** @var (callable(string): bool)|null */
    private $existenceProbe;

    /**
     * @param (callable(string): bool)|null $existenceProbe Stands in for the filesystem and
     *     for the sleep between probes, so a test drives the loop without sleeping it.
     */
    public function __construct(
        private readonly MonotonicClock $clock,
        ?callable                       $existenceProbe = null,
    ) {
        $this->existenceProbe = $existenceProbe;
    }

    /**
     * Returns whether this host saw the old path gone and the new path present before
     * {@see SettingsRegistry::REMOTE_RENAME_WAIT_SECONDS} passed.
     */
    public function untilSeen(string $oldPath, string $newPath): bool
    {
        $deadline = $this->clock->now() + SettingsRegistry::REMOTE_RENAME_WAIT_SECONDS;

        while (true) {
            if ($this->seenNow($oldPath, $newPath)) {
                return true;
            }
            if ($this->clock->now() >= $deadline) {
                return false;
            }
            if ($this->existenceProbe === null) {
                usleep(SettingsRegistry::REMOTE_RENAME_POLL_MICROSECONDS);
            }
        }
    }

    /** Returns whether this host sees the old path gone and the new path present now, without waiting. */
    public function seenNow(string $oldPath, string $newPath): bool
    {
        return !$this->exists($oldPath) && $this->exists($newPath);
    }

    private function exists(string $path): bool
    {
        if ($this->existenceProbe !== null) {
            return ($this->existenceProbe)($path);
        }

        $directory = @opendir(dirname($path));
        if ($directory !== false) {
            closedir($directory);
        }
        clearstatcache(true, $path);

        return file_exists($path);
    }
}
