<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\AppDataRoot;

/**
 * Makes exactly one process at a time run the schema migration.
 *
 * A web worker, the scheduler and a task worker spawned by a webhook all boot the same
 * `Bootstrap`, all call `migrate()`, and all start applying steps at the same moment, with only
 * SQLite's busy timeout between them. Steps are idempotent and writes serialize, so that mostly
 * survived, which is not a word for a code path that rewrites tables.
 *
 * It is an advisory `flock()` on a file under the runtime directory, which is the right
 * primitive because the lock has to be observable to a process that has not opened the database
 * and has to be released by the OS when the holder dies. A lock row inside the database being
 * migrated satisfies neither.
 *
 * {@see acquire()} blocks. A CLI worker that arrives mid-migration waits for the schema it is
 * about to use rather than proceeding against the old one. The web tier never blocks here,
 * because it hands off to a detached runner and serves the progress page instead. See
 * {@see MigrationCoordinator::handOff()}.
 */
final class MigrationLock
{
    public const string FILE_NAME = AppDataRoot::MIGRATION_LOCK;

    /**
     * How many times this process has taken each lock path.
     *
     * It is what makes the lock reentrant. Without it the migration runner deadlocks against
     * itself, which it did on the first end-to-end run: `bin/migrate.php` takes the lock so
     * duplicate spawns exit, then boots, and {@see SchemaMigrator::migrate()} takes it again
     * through a different instance. `flock()` is per-handle rather than per-process, so the
     * second `LOCK_EX` waits on the first forever, inside the same process. It showed up as a
     * runner that logged the start of the migration and then sat at 0 of 5 steps while the
     * browser showed a progress bar that would never move.
     *
     * It is static and keyed by path because the two holders are different objects by design.
     * One is an entry-point concern and the other a service resolved from the container, and
     * neither has to know the other exists.
     *
     * @var array<string, int> path => how many acquires are outstanding here
     */
    private static array $depth = [];

    /** @var resource|null Held for the lifetime of the lock. */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Takes the lock, waiting for whoever has it.
     *
     * False means the lock file could not be opened, which is a broken data root rather than
     * contention. A caller proceeds anyway, because refusing to migrate when a lock file cannot
     * be created turns a permissions problem into a dead app, and what that leaves is the
     * un-serialized behavior this class replaced.
     */
    public function acquire(): bool
    {
        // The lock is already this process's, so it counts the nesting and returns rather than
        // waiting on itself.
        if ((self::$depth[$this->path] ?? 0) > 0) {
            self::$depth[$this->path]++;

            return true;
        }

        $handle = $this->open();
        if ($handle === null) {
            return false;
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;
        self::$depth[$this->path] = 1;

        return true;
    }

    public function release(): void
    {
        $depth = self::$depth[$this->path] ?? 0;
        if ($depth > 1) {
            self::$depth[$this->path] = $depth - 1;

            return;
        }
        unset(self::$depth[$this->path]);

        if ($this->handle === null) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    /**
     * Whether another process is holding the lock now.
     *
     * It is answered by trying to take the lock without blocking and giving it straight back, so
     * it is a snapshot and the answer may have changed by the time the caller acts. That suits
     * its one use, which is deciding whether a migration runner still looks alive before spawning
     * another. A spawn that races anyway is harmless, because the runner takes this same lock and
     * exits when it loses.
     */
    public function isHeldByAnother(): bool
    {
        // This process's own hold is not another process's. Without this the answer would be
        // true for the process doing the migration, which reads as an unrelated runner.
        if ((self::$depth[$this->path] ?? 0) > 0) {
            return false;
        }

        $handle = $this->open();
        if ($handle === null) {
            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return true;
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return false;
    }

    /** @return resource|null */
    private function open()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return null;
        }

        $handle = @fopen($this->path, 'c');

        return is_resource($handle) ? $handle : null;
    }
}
