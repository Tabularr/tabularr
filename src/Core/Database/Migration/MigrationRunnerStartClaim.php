<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPlace;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Records when a migration runner was last started and which process it is, so one start covers the
 * moment before the runner holds {@see MigrationLock}.
 *
 * `bin/migrate.php` takes the lock tens of milliseconds after it is spawned. Every worker boot
 * and gated request in that window finds the lock free, and without this record each of them
 * starts a runner that loses the lock and exits. A start within the window is skipped, and an
 * older one is taken as a runner that died before it held the lock, so it is replaced.
 *
 * A runner that is gone from this computer holds no claim, so a start of Tabularr that follows a killed
 * update goes on with the update at once rather than once the window has passed. Only a process of the same
 * {@see ProcessPlace} can be told gone. One in another container or on another computer keeps its claim, and
 * so does one whose pid was not recorded yet, because the claim is what keeps two runners from starting at
 * once. The runner that replaces a gone one keeps its own claim for the whole window, so a runner that ends
 * each time it starts is not started again by every request.
 *
 * The file is read and written under an exclusive `flock()`, which separates the threads of
 * one FrankenPHP process as well as separate processes, because each opens its own handle.
 */
final class MigrationRunnerStartClaim
{
    public const string FILE_NAME = AppDataRoot::MIGRATION_RUNNER_STARTED;

    private readonly ?string $place;

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the recorded runner still runs, {@see ProcessIdentity::presence()} by default.
     * @param ?string $place The place of this process, {@see ProcessPlace::current()} by default.
     */
    public function __construct(
        private readonly string $path,
        private readonly int $windowSeconds,
        private readonly ?\Closure $presenceOf = null,
        ?string $place = null,
    ) {
        $this->place = $place ?? ProcessPlace::current();
    }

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
        return $this->withRecord(function (array $record, \Closure $write) use ($now): ?int {
            $age = is_int($record['started_at'] ?? null) ? $now - $record['started_at'] : -1;
            // A negative age is a clock that stepped backwards, which proves nothing about a
            // runner, so it is replaced like a stale record.
            $isInWindow = $age >= 0 && $age < $this->windowSeconds;
            $replacesAGoneRunner = $isInWindow && ($record['replaces_a_gone_runner'] ?? false) !== true && $this->isGone($record);
            if ($isInWindow && !$replacesAGoneRunner) {
                return $age;
            }
            $write(['started_at' => $now, 'replaces_a_gone_runner' => $replacesAGoneRunner]);

            return null;
        });
    }

    /** Records which process the start claimed at `$claimedAt` is, unless another start was claimed since. */
    public function startedAs(int $claimedAt, ProcessIdentity $runner): void
    {
        if (!$runner->isSet() || $this->place === null) {
            return;
        }
        $this->withRecord(function (array $record, \Closure $write) use ($claimedAt, $runner): ?int {
            if (($record['started_at'] ?? null) === $claimedAt && !isset($record['pid'])) {
                $write(['pid' => $runner->pid, 'start_mark' => $runner->startMark, 'place' => $this->place] + $record);
            }

            return null;
        });
    }

    /** @param array<string, mixed> $record */
    private function isGone(array $record): bool
    {
        $runner = new ProcessIdentity(Cast::toInt($record['pid'] ?? 0), Cast::toString($record['start_mark'] ?? ''));
        if (!$runner->isSet() || $this->place === null || ($record['place'] ?? null) !== $this->place) {
            return false;
        }

        return ($this->presenceOf !== null ? ($this->presenceOf)($runner) : $runner->presence()) === ProcessPresence::Gone;
    }

    /**
     * Runs `$work` on the record while this process alone holds the file, and gives its answer, or null
     * when the file cannot be opened or locked.
     *
     * @param \Closure(array<string, mixed>, \Closure(array<string, mixed>): void): ?int $work
     */
    private function withRecord(\Closure $work): ?int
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

            return $work(Json::decodeObjectOrEmpty((string) stream_get_contents($handle)), static function (array $record) use ($handle): void {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) Json::encodeValue($record));
                fflush($handle);
            });
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
