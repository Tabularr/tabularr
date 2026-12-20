<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Context;

use App\Core\Utils\PathNormalizer;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskLifecycleService;

class TaskExecutionContext
{
    /** @var array<int, string> */
    private readonly array $targetPaths;
    private readonly string $triggerSource;
    private readonly string $origin;

    /**
     * @param array<int, string> $targetPaths
     * @param array<string, mixed> $config
     * @param array<string, mixed> $plan the structured per-file plan ([] when the job carries none)
     * @param string $origin where the run was started from, or empty when its label says it
     * @param int|null $retryOfJobId the run this one retries, or null for a run that is not a retry
     * @param int|null $realRunOfJobId the dry run this one carries out for real, or null
     */
    public function __construct(
        private readonly int $jobId,
        private readonly string $taskKey,
        /** @var array<string, mixed> */
        private readonly array $config,
        array $targetPaths,
        private readonly ?int $mediaFileId,
        /** @var array<string, mixed> */
        private readonly array $plan = [],
        string $triggerSource = 'manual',
        string $origin = '',
        private readonly ?int $retryOfJobId = null,
        private readonly ?int $realRunOfJobId = null,
    ) {
        $this->targetPaths = array_values(array_filter(array_map(PathNormalizer::asGiven(...), $targetPaths), static fn(string $p): bool => $p !== ''));
        $this->triggerSource = trim($triggerSource) !== '' ? trim($triggerSource) : 'manual';
        $this->origin = trim($origin) !== '' ? trim($origin) : $this->triggerSource;
    }

    public function getJobId(): int
    {
        return $this->jobId;
    }

    public function getTaskKey(): string
    {
        return $this->taskKey;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    /** @return array<int, string> */
    public function getTargetPaths(): array
    {
        return $this->targetPaths;
    }

    /** The first target path, which is the primary one, or null when none was set. */
    public function getPrimaryPath(): ?string
    {
        return $this->targetPaths[0] ?? null;
    }

    public function getMediaFileId(): ?int
    {
        return $this->mediaFileId;
    }

    /**
     * The structured per-file plan this job carries, or `[]` when it has none. It is the raw
     * plan array, already validated at launch, and the batch adapter re-hydrates it into the
     * task's plan DTO.
     *
     * @return array<string, mixed>
     */
    public function getPlan(): array
    {
        return $this->plan;
    }

    /** The run this one retries, or null for a run that is not a retry. */
    public function getRetryOfJobId(): ?int
    {
        return $this->retryOfJobId;
    }

    /** The dry run this one carries out for real, or null for a run Run for Real did not start. */
    public function getRealRunOfJobId(): ?int
    {
        return $this->realRunOfJobId;
    }

    /** The run's trigger source, a label for filtering runs that decides nothing about the run. */
    public function getTriggerSource(): string
    {
        return $this->triggerSource;
    }

    /** Where the run was started from, which decides how it behaves. */
    public function getOrigin(): string
    {
        return $this->origin;
    }

    /**
     * Whether a person, a schedule or the CLI started the run. A trigger, an API call or the
     * app itself did not, and File List Source's Automatic walks the disk for such a run. The
     * run's origin answers, so an API call's label cannot claim a person's run.
     */
    public function startedByPersonOrSchedule(): bool
    {
        return self::isPersonOrScheduleSource($this->origin);
    }

    /** Whether the run is a Read Detailed MediaInfo and Run Again, which reads the Detailed MediaInfo of each file that waits for it. */
    public function readsDetailedMediaInfoFirst(): bool
    {
        return $this->origin === TaskLifecycleService::READ_DETAILED_AND_RETRY;
    }

    /** Whether a person started the run, from the app, with a schedule's Run Now or at the CLI. */
    public function startedByPerson(): bool
    {
        return TaskRunEventRecorder::isStartedByPerson($this->origin);
    }

    /** Whether a run from the origin `$origin` was started by a person, a schedule or the CLI. */
    public static function isPersonOrScheduleSource(string $origin): bool
    {
        return TaskRunEventRecorder::isStartedByPerson($origin) || self::isScheduleSource($origin);
    }

    /**
     * Whether a schedule started the run, at its time, as a catch-up or from Run Now. The
     * schedule runs again over the same scope, so it retries what this run deferred.
     */
    public function belongsToASchedule(): bool
    {
        return self::isScheduleSource($this->origin);
    }

    /**
     * Whether a run from the origin `$origin` runs again over the same files without a person
     * choosing each run: a schedule's, from Run Now too, a trigger's, an API call's, or one the app
     * starts itself. A person who starts a run in the app or at the CLI chooses that run. Edit Tracks
     * asks it, because such a run changes a file whose presets never settle only once.
     */
    public static function runsAgainOverTheSameFiles(string $origin): bool
    {
        return self::isScheduleSource($origin) || !TaskRunEventRecorder::isStartedByPerson($origin);
    }

    /** Whether this run runs again over the same files, as {@see runsAgainOverTheSameFiles()} reads its origin. */
    public function runsAgainOverTheSameFilesNow(): bool
    {
        return self::runsAgainOverTheSameFiles($this->origin);
    }

    /** Whether the origin `$triggerSource` is a schedule's, at its time, as a catch-up, or from Run Now. */
    public static function isScheduleSource(string $triggerSource): bool
    {
        return in_array($triggerSource, [
            ScheduledTaskLauncher::TRIGGER_SCHEDULE,
            ScheduledTaskLauncher::TRIGGER_CATCHUP,
            ScheduledTaskLauncher::TRIGGER_MANUAL,
        ], true);
    }
}
