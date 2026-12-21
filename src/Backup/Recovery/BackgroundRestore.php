<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Json;

/**
 * The record of a restore that a gate page started in the background, in the runtime directory,
 * which the progress page reads and `bin/restore-in-background.php` writes.
 *
 * A restore of a backup of several gigabytes takes minutes, which a request cannot hold without
 * leaving the page blank, so the page that confirms it starts a process of its own and draws its
 * progress from this record. The process holds an advisory `flock()` on a lock file for its whole
 * run, which the OS releases when the process dies, so a record that says running while nothing
 * holds the lock, past {@see SettingsRegistry::BACKGROUND_RESTORE_START_WINDOW_SECONDS} after the start, belongs to a restore that
 * ended without a word. The window covers the moment between the start and the process taking
 * the lock. {@see claim()} decides under a lock of its own, so a second press of Restore Backup,
 * from the same browser or another, starts no second restore.
 *
 * The record is removed once the restore puts the backup in place, because the next start then
 * finds a database it opens and brings it up to date behind the Updating the Database page.
 */
final readonly class BackgroundRestore
{
    public const string FILE_NAME = AppDataRoot::BACKGROUND_RESTORE_FILE;

    /** The lock the restore process holds while it runs. */
    public const string LOCK_NAME = AppDataRoot::BACKGROUND_RESTORE_LOCK;

    /** The lock that makes the look and the start of {@see claim()} one step. */
    public const string CLAIM_NAME = AppDataRoot::BACKGROUND_RESTORE_CLAIM;

    public function __construct(private string $runtimeDir) {}

    public static function in(string $runtimeDir): self
    {
        return new self(rtrim($runtimeDir, '/\\'));
    }

    /** The restore recorded, running or failed, or null when there is none. */
    public function read(): ?BackgroundRestoreSnapshot
    {
        $raw = @file_get_contents($this->path(self::FILE_NAME));
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = Json::decodeValue($raw, $error);

        return is_array($decoded) ? BackgroundRestoreSnapshot::fromArray($decoded) : null;
    }

    /**
     * The restore that runs now, or null. A record of a running restore whose process is gone is
     * turned into a failure here, so the page says what happened rather than waiting for good.
     * The process records the folder it copies the backup to at its first step, so a record with
     * none is a restore whose process has not started yet, which gets a short while to start
     * before it counts as gone.
     */
    public function running(): ?BackgroundRestoreSnapshot
    {
        $snapshot = $this->read();
        if ($snapshot === null || $snapshot->failed()) {
            return null;
        }
        if ($this->lockHeldByAnother()) {
            return $snapshot;
        }
        if ($snapshot->stagingPath === '' && time() - $snapshot->startedAt < SettingsRegistry::BACKGROUND_RESTORE_START_WINDOW_SECONDS) {
            return $snapshot;
        }
        $this->fail(
            'The restore stopped without a word, as a process does when the system stops it. '
            . 'Nothing was put in place unless the database opens now.',
            false,
        );

        return null;
    }

    /** Records a restore as started, unless one runs, and says whether it did. */
    public function claim(BackgroundRestoreKind $kind, string $backup, int $bytes): bool
    {
        return $this->underClaimLock(function () use ($kind, $backup, $bytes): bool {
            if ($this->running() !== null) {
                return false;
            }

            return $this->write(new BackgroundRestoreSnapshot($kind, $backup, RestoreStep::Copy, time(), $bytes, ''));
        });
    }

    /**
     * Takes the lock a running restore holds, for the restore process, or returns null when
     * another process holds it.
     *
     * @return resource|null The open lock file, which the process keeps until it ends.
     */
    public function holdForRun(): mixed
    {
        $handle = $this->openLock(self::LOCK_NAME);
        if ($handle === null) {
            // A lock file that cannot be opened runs the restore unheld, because the restore
            // holds the database recovery lock and looks at the files again inside it.
            $unheld = @fopen('php://memory', 'r');

            return $unheld === false ? null : $unheld;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Records the step the restore is at.
     *
     * @param string $stagingPath Where the restore copies the backup, whose size tells how far the copy is.
     */
    public function step(RestoreStep $step, string $stagingPath): void
    {
        $snapshot = $this->read();
        if ($snapshot !== null) {
            $this->write(new BackgroundRestoreSnapshot($snapshot->kind, $snapshot->backup, $step, $snapshot->startedAt, $snapshot->bytes, $stagingPath !== '' ? $stagingPath : $snapshot->stagingPath));
        }
    }

    /**
     * Records why the restore failed, which the page shows until the next start.
     *
     * @param bool $namesFolders Whether the reason can name folders, which only a browser on this computer reads.
     */
    public function fail(string $error, bool $namesFolders): void
    {
        $snapshot = $this->read();
        if ($snapshot !== null) {
            $this->write(new BackgroundRestoreSnapshot($snapshot->kind, $snapshot->backup, $snapshot->step, $snapshot->startedAt, $snapshot->bytes, $snapshot->stagingPath, $error, $namesFolders));
        }
    }

    /** Removes the record, once the backup is in place or the failure was read and is out of date. */
    public function clear(): void
    {
        @unlink($this->path(self::FILE_NAME));
    }

    private function lockHeldByAnother(): bool
    {
        $handle = $this->openLock(self::LOCK_NAME);
        if ($handle === null) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }

    /**
     * @param \Closure(): bool $work
     */
    private function underClaimLock(\Closure $work): bool
    {
        $handle = $this->openLock(self::CLAIM_NAME);
        if ($handle === null) {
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

    /** @return resource|null */
    private function openLock(string $name): mixed
    {
        if (!is_dir($this->runtimeDir)) {
            @mkdir($this->runtimeDir, 0775, true);
        }
        $handle = @fopen($this->path($name), 'c');

        return $handle === false ? null : $handle;
    }

    /**
     * Writes the record in place under a lock, because a reader that meets a half-written file
     * reads no record and asks again at its next poll.
     */
    private function write(BackgroundRestoreSnapshot $snapshot): bool
    {
        $encoded = Json::encodeValue($snapshot->toArray(), JSON_UNESCAPED_SLASHES);

        return $encoded !== null && @file_put_contents($this->path(self::FILE_NAME), $encoded, LOCK_EX) !== false;
    }

    private function path(string $name): string
    {
        return $this->runtimeDir . '/' . $name;
    }
}
