<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;

/**
 * When the background runner first started in this launch of the server, and how much of the
 * startup wait, {@see SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS}, is left.
 *
 * Nothing Tabularr starts by itself runs in the first minutes after it starts, so the person who
 * opens its pages meets a calm app. {@see \App\Tasks\Execution\AfterStartupLauncher} reads this to
 * hold such a run until the wait ends. The wait counts from the runner's first start, which
 * {@see BackgroundRunner} records through {@see begin()} once it holds the lease. A runner that
 * recycles, or that the server starts again after one ended, belongs to the same launch, so it
 * keeps the first start and the wait does not begin again. A restart of the server is a new
 * launch, which waits again.
 *
 * The start is kept in a file under the runtime directory, keyed to the launch that
 * {@see \App\Core\Process\ServerProcess::launchKey()} names, because the server, the runner it
 * started, and every successor of that runner name the same launch. A process of a launch whose
 * runner has not started yet, as `bin/migrate.php` before it starts the runner, reads the whole
 * wait from now, which is when the runner is about to start.
 *
 * The wait is measured on the system's monotonic clock, which every process of the machine reads
 * alike and which a change of the time of day does not move, so a clock that is set back never
 * holds a run for longer than the wait and one that is set forward, as when a machine without a
 * battery-backed clock learns the time after it booted, never ends the wait early. The monotonic
 * clock begins again when the machine starts, so a start on file that lies ahead of it was made
 * before the machine last started and is not this launch's, even where the launch is named by a
 * pid that the new boot handed out again. The time of day is kept beside it only for the log.
 */
final class RunnerStartupWait
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::RUNNER_FIRST_START;

    /** Whether this process is the first runner of its launch, whose {@see begin()} began the wait. */
    private bool $beganTheWait = false;

    /** The first start this process recorded or read for its launch, on the monotonic clock. */
    private ?float $firstStart = null;

    /**
     * @param string $path The file that holds the first start.
     * @param string $launch The server's launch, {@see \App\Core\Process\ServerProcess::launchKey()}.
     * @param \Closure(): int $wallClock The time of day in seconds, which only the log reads.
     * @param MonotonicClock $clock The system's monotonic clock, `hrtime()`, which every process of
     *        the machine reads alike, so a successor reads the start its predecessor wrote.
     */
    public function __construct(
        private readonly string $path,
        private readonly string $launch,
        private readonly \Closure $wallClock,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * Records now as the runner's first start, unless the file already holds a start of this
     * launch, which a runner before this one in the launch recorded. It returns the time of day at
     * which the wait ends, for the log.
     */
    public function begin(): int
    {
        $recorded = $this->recorded();
        if ($recorded !== null) {
            $this->firstStart = $recorded;

            return ($this->wallClock)() + $this->secondsLeft();
        }
        $now = $this->clock->now();
        $encoded = Json::encodeValue(['launch' => $this->launch, 'started_clock' => $now, 'started_at' => ($this->wallClock)()]);
        // A start that cannot be written holds the wait in this process alone, so a runner that
        // recycles meanwhile waits again, which costs a few minutes and never a run.
        if ($encoded !== null && @file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            @mkdir(dirname($this->path), 0775, true);
            @file_put_contents($this->path, $encoded, LOCK_EX);
        }
        $this->firstStart = $now;
        $this->beganTheWait = true;

        return ($this->wallClock)() + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
    }

    /**
     * The runner's first start in this launch on the monotonic clock, as this process recorded or
     * read it, or null while the file holds none of this launch.
     */
    public function firstStart(): ?float
    {
        return $this->firstStart ??= $this->recorded();
    }

    /** Whether this process began the wait, as the first runner of a launch does and its successors do not. */
    public function beganTheWait(): bool
    {
        return $this->beganTheWait;
    }

    /** How many seconds of the startup wait are left, 0 once it has ended, and never more than the wait. */
    public function secondsLeft(): int
    {
        $this->firstStart();
        $now = $this->clock->now();
        $elapsed = $this->firstStart === null ? 0.0 : max(0.0, $now - $this->firstStart);

        return max(0, (int) ceil(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - $elapsed));
    }

    /**
     * The first start the file holds for this launch, or null when it holds none: a file of
     * another launch, one cut short, or one written before the machine last started.
     */
    private function recorded(): ?float
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }
        $fields = Json::decodeObjectOrEmpty($raw);
        $startedClock = $fields['started_clock'] ?? null;
        if (Cast::toString($fields['launch'] ?? '') !== $this->launch || !is_int($startedClock) && !is_float($startedClock)) {
            return null;
        }

        return (float) $startedClock <= $this->clock->now() ? (float) $startedClock : null;
    }
}
