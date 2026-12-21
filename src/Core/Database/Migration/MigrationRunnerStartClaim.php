<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;

/**
 * Records when a migration runner was last started, so one start covers the moment before the
 * runner holds {@see MigrationLock}.
 *
 * `bin/migrate.php` takes the lock tens of milliseconds after it is spawned. Every worker boot
 * and gated request in that window finds the lock free, and without this record each of them
 * starts a runner that loses the lock and exits. A start within the window is skipped, and an
 * older one is taken as a runner that died before it held the lock, so it is replaced.
 *
 * The file is read and written under an exclusive `flock()`, which separates the threads of
 * one FrankenPHP process as well as separate processes, because each opens its own handle.
 */
final class MigrationRunnerStartClaim
{
    public const string FILE_NAME = AppDataRoot::MIGRATION_RUNNER_STARTED;

    public function __construct(
        private readonly string $path,
        private readonly int $windowSeconds,
    ) {}

    public static function atDefaultPath(): self
    {
        return new self(
            AppDataRoot::runtimeDir() . '/' . self::FILE_NAME,
            SettingsRegistry::MIGRATION_RUNNER_START_WINDOW_SECONDS,
        );
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Records a start at `$now` and returns null, or returns the seconds since the recorded
     * start when that is inside the window and the caller must not start another runner.
     *
     * A record that cannot be read or written claims the start, because the runner's own lock
     * still lets only one of them migrate.
     */
    public function claim(int $now): ?int
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return null;
        }

        $handle = @fopen($this->path, 'c+');
        if (!is_resource($handle)) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }

            $recorded = trim((string) stream_get_contents($handle));
            $age = ctype_digit($recorded) ? $now - (int) $recorded : -1;
            // A negative age is a clock that stepped backwards, which proves nothing about a
            // runner, so it is replaced like a stale record.
            if ($age >= 0 && $age < $this->windowSeconds) {
                return $age;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $now);
            fflush($handle);

            return null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
