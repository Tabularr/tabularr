<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\FinishedOutput;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Jobs\TaskJob;

/**
 * The options a new run takes from a run it repeats, for Retry, Run for Real, Edit Options, and Run
 * Again with Other Options.
 *
 * They are read through {@see SavedTaskOptions::forRun()}, so the new run has the defaults that
 * changed since the run was saved. A Finished Output that equals the default the run recorded when
 * it started was chosen by nobody, because a command line run stores every value it resolved and
 * the Run Task panel once sent every value it showed, so it is left out and the new run follows the
 * setting. One that differs from the recorded default is a person's choice, which the new run keeps.
 */
final class RepeatedRunOptions
{
    public function __construct(
        private readonly TaskRegistry          $taskRegistry,
        private readonly JobSettingsRepository $jobSettings,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /** @return array<string, mixed> */
    public function of(TaskJob $job): array
    {
        $ranWith = $job->taskOptions();
        $options = self::atThisVersion($job, $this->taskRegistry);
        $chosen = FinishedOutput::fromStored($ranWith[FinishedOutput::OPTION] ?? null);
        if ($chosen === null) {
            return $options;
        }
        $recorded = $this->jobSettings->forJob($job->id)->log($this->resultHandler, __METHOD__);
        $default = $recorded->isFailure() ? null : FinishedOutput::fromStored($recorded->getValue()[FinishedOutput::OPTION]['value'] ?? null);
        if ($default === null) {
            return $options;
        }

        return FinishedOutput::withoutDefault(array_replace($options, [FinishedOutput::OPTION => $chosen->value]), $default);
    }

    /**
     * The run's options with every default that changed since it was saved, or as they are when the
     * query did not read their version.
     *
     * @return array<string, mixed>
     */
    public static function atThisVersion(TaskJob $job, TaskRegistry $registry): array
    {
        return $job->optionsVersion === null
            ? $job->taskOptions()
            : SavedTaskOptions::forRun($registry->get($job->taskKey), $job->taskOptions(), $job->optionsVersion);
    }
}
