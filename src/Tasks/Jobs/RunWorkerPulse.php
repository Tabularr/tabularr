<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Process\ProcessPresence;

/**
 * Whether a running run's worker is still working, as its card on the Task Dashboard says it.
 *
 * A worker whose process is gone is {@see self::GONE}, and one whose process is stopped, as by
 * SIGSTOP, is {@see self::STOPPED}, because neither runs any code. One that has written
 * nothing, neither a log line at any level nor its row, for
 * {@see SettingsRegistry::RUN_WORKER_SILENT_LIMIT_SECONDS} is {@see self::SILENT}, which covers
 * a worker that waits on something that never answers. Every other worker is {@see self::WORKING}, including one whose
 * process cannot be confirmed, because the time it last wrote decides for that one.
 */
final readonly class RunWorkerPulse
{
    public const string WORKING = 'working';
    public const string SILENT = 'silent';
    public const string GONE = 'gone';
    public const string STOPPED = 'stopped';

    private function __construct(
        public int $jobId,
        public string $state,
        public int $quietSeconds,
    ) {}

    /**
     * @param int $lastActiveAt When the run last logged a line or wrote its row, in seconds since
     *        the epoch, or 0 when neither time can be read, which counts as no quiet at all.
     * @param int $now The time now, in seconds since the epoch.
     * @param bool $stopped Whether the worker's process is stopped, as by SIGSTOP.
     */
    public static function read(int $jobId, ProcessPresence $presence, int $lastActiveAt, int $now, bool $stopped = false): self
    {
        $quiet = $lastActiveAt > 0 ? max(0, $now - $lastActiveAt) : 0;
        $state = match (true) {
            $presence === ProcessPresence::Gone => self::GONE,
            $stopped => self::STOPPED,
            $quiet >= SettingsRegistry::RUN_WORKER_SILENT_LIMIT_SECONDS => self::SILENT,
            default => self::WORKING,
        };

        return new self($jobId, $state, $quiet);
    }
}
