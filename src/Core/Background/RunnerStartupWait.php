<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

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
 */
final class RunnerStartupWait
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = 'runner-first-start.json';

    /** The first start this process recorded or read for its launch, as a Unix time. */
    private ?int $firstStart = null;

    /**
     * @param string $path The file that holds the first start.
     * @param string $launch The server's launch, {@see \App\Core\Process\ServerProcess::launchKey()}.
     * @param \Closure(): int $wallClock The time of day in seconds.
     */
    public function __construct(
        private readonly string $path,
        private readonly string $launch,
        private readonly \Closure $wallClock,
    ) {}

    /**
     * Records now as the runner's first start, unless the file already holds a start of this
     * launch, which a runner before this one in the launch recorded. It returns the first start.
     */
    public function begin(): int
    {
        $recorded = $this->recorded();
        if ($recorded !== null) {
            return $this->firstStart = $recorded;
        }
        $now = ($this->wallClock)();
        $encoded = Json::encodeValue(['launch' => $this->launch, 'started_at' => $now]);
        // A start that cannot be written holds the wait in this process alone, so a runner that
        // recycles meanwhile waits again, which costs a few minutes and never a run.
        if ($encoded !== null && @file_put_contents($this->path, $encoded, LOCK_EX) === false) {
            @mkdir(dirname($this->path), 0775, true);
            @file_put_contents($this->path, $encoded, LOCK_EX);
        }

        return $this->firstStart = $now;
    }

    /** How many seconds of the startup wait are left, 0 once it has ended. */
    public function secondsLeft(): int
    {
        $start = $this->firstStart ?? $this->recorded();
        $this->firstStart = $start;
        $now = ($this->wallClock)();

        return max(0, ($start ?? $now) + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - $now);
    }

    /** The first start the file holds for this launch, or null when it holds none. */
    private function recorded(): ?int
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }
        $fields = Json::decodeObjectOrEmpty($raw);
        $startedAt = Cast::toInt($fields['started_at'] ?? 0);
        if (Cast::toString($fields['launch'] ?? '') !== $this->launch || $startedAt <= 0) {
            return null;
        }

        return $startedAt;
    }
}
