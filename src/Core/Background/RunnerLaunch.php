<?php

declare(strict_types=1);

namespace App\Core\Background;

/**
 * One launch of a background runner by {@see BackgroundSupervisor}, as
 * {@see RunnerLaunchRecord} keeps it.
 */
final readonly class RunnerLaunch
{
    /**
     * @param string $leaseToken The token the supervisor claimed the lease under for this launch.
     * @param int $launcherPid The pid of the process that launched the runner, which the lease names
     *        as its holder until the runner takes it over.
     * @param int $pid The pid of the process the launch started, or 0 while it is not known.
     * @param string $startMark {@see \App\Core\Utils\ProcessUtils::startMarkBySpawning()} for the
     *        pid, or '' when the host could not read it, which leaves the pid as the only evidence.
     * @param float $startedClock When the launch began, on the system's monotonic clock.
     * @param int $startedAt When the launch began, by the time of day, as the lease's heartbeat is.
     * @param int $failedStarts How many launches in a row before this one ended while they started.
     * @param string $spawnError Why no process could be started, or '' when one was.
     * @param int $logOffset The size of the runner's log when the launch began, so what this runner
     *        wrote to it can be told from what earlier ones wrote.
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $leaseToken,
        public int    $launcherPid,
        public int    $pid,
        public string $startMark,
        public float  $startedClock,
        public int    $startedAt,
        public int    $failedStarts,
        public string $spawnError = '',
        public int    $logOffset = 0,
    ) {}

    /** This launch with the process it started, or the reason it started none. */
    public function withOutcome(int $pid, string $startMark, string $spawnError): self
    {
        return new self($this->leaseToken, $this->launcherPid, $pid, $startMark, $this->startedClock, $this->startedAt, $this->failedStarts, $spawnError, $this->logOffset);
    }
}
