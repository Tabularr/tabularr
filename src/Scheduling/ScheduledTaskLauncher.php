<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;

/**
 * Translates a {@see Schedule} row into a {@see TaskHandler::launch()} input and fires it.
 * This is the one place that knows how a schedule maps onto the task engine, so the
 * scheduler loop stays a driver for what is due and nothing more.
 *
 * The `scan_gates` schedule option becomes a top-level launch key, and TaskHandler
 * propagates it to the scan subprocess through the environment. See
 * TaskHandler::launch().
 *
 * A library-scan schedule with no explicit target paths resolves to every active library
 * path at launch time, through the scan-all path, so the scope stays fresh as libraries
 * change and no `run_all` config plumbing is needed.
 *
 * Everything else passes straight through, covering the preset id, the remaining options
 * and the target paths. TaskHandler still whitelist-sanitizes a per-run option override.
 */
class ScheduledTaskLauncher
{
    /**
     * The `trigger_source` values a scheduled launch can carry. They are display and filter
     * labels alone. Nothing prefix-matches this field, so a new value here changes no
     * behavior and only lets the task dashboard say why a job ran.
     *
     * TRIGGER_CATCHUP is the one that earns its keep. A make-up run for a schedule missed
     * while the app was down starts at an hour nothing is scheduled for, and without a
     * label of its own it is indistinguishable from an ordinary scheduled run a user would
     * then have no way to explain.
     */
    public const string TRIGGER_SCHEDULE = 'schedule';
    public const string TRIGGER_MANUAL = 'schedule-manual';
    public const string TRIGGER_CATCHUP = 'schedule-catchup';

    public function __construct(
        private readonly TaskHandler       $taskHandler,
        private readonly LibraryRepository $libraryRepository,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly TaskRegistry      $taskRegistry,
        private readonly UnschedulableTaskSchedules $unschedulable,
    ) {}

    /**
     * Fire a schedule's task. It returns the launched job id, or 0 when the launch was a
     * no-op because the task engine reports the work is already active, which the scheduler
     * treats as an overlap skip. A failure Result means the launch could not be attempted.
     *
     * $triggerSource distinguishes an automatic scheduler tick,
     * {@see self::TRIGGER_SCHEDULE}, from a user pressing Run Now on the Schedules page,
     * {@see self::TRIGGER_MANUAL}, and from a make-up run for a schedule missed while the
     * app was down, {@see self::TRIGGER_CATCHUP}. All three take the same launch path.
     * `$startDelaySeconds` queues the run to start that much later, through
     * {@see TaskHandler::launchDelayed()}, for a schedule whose time fell just before Tabularr
     * started and whose run waits for the end of the startup wait.
     *
     * @return Result<int>
     */
    public function launch(Schedule $schedule, string $triggerSource = self::TRIGGER_SCHEDULE, int $startDelaySeconds = 0): Result
    {
        // A person's schedule of a task that can no longer run on one, or whose preset sets an
        // option the task refuses on a schedule, never launches, whether it came due or a
        // person pressed Run Now. The scheduler passes over both before it gets here.
        $refusal = $this->unschedulable->launchRefusal($schedule);
        if ($refusal !== '') {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // scan_gates travels as a top-level launch key, and TaskHandler forwards it to the
        // scan subprocess through the environment. It is not an overridable per-run option,
        // so stripping it from the options avoids a dropped-option warning on every
        // scheduled scan.
        $options = SavedTaskOptions::forRun(
            $this->taskRegistry->get($schedule->taskKey),
            $schedule->options,
            $schedule->optionsVersion ?? TaskOptionHistory::VERSION,
            $schedule->presetIds === [],
        );
        $scanGates = $options['scan_gates'] ?? null;
        unset($options['scan_gates']);

        $input = [
            'task_key'        => $schedule->taskKey,
            'trigger_source' => $triggerSource,
            'schedule_id'    => $schedule->id,
            'options'        => $options,
        ];

        if ($schedule->presetIds !== []) {
            $input['preset_ids'] = $schedule->presetIds;
        }

        if (is_string($scanGates) && $scanGates !== '') {
            $input['scan_gates'] = $scanGates;
        }

        $targetPathsResult = $this->resolveTargetPaths($schedule);
        if ($targetPathsResult->isFailure()) {
            return $targetPathsResult;
        }
        $targetPaths = $targetPathsResult->getValue();
        if ($targetPaths !== []) {
            $input['target_paths'] = $targetPaths;
        }

        $launchResult = $startDelaySeconds > 0 ? $this->taskHandler->launchDelayed([...$input, TaskJob::STARTUP_WAIT_OPTION => true], $startDelaySeconds) : $this->taskHandler->launch($input);
        if ($triggerSource === self::TRIGGER_MANUAL) {
            // Run Now shows the refusal, and nobody waits for a run that came due.
            $launchResult = $launchResult->asAnswer();
        }
        $launchResult->log($this->resultHandler, __METHOD__);
        if ($launchResult->isFailureOrNoOp()) {
            // This reads getStatus() rather than isFailure(), because the isFailureOrNoOp()
            // narrowing to never trips PHPStan's ImpossibleCheckType analysis of
            // isFailure().
            // The refusal was logged above as its one Events row, so the restatement that
            // names the schedule is a debug line.
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                return Result::runtimeFailure('Launch failed for schedule "' . LogText::name($schedule->scheduleName) . '": ' . ReaderMessage::of($launchResult), LogLevel::Debug)->withCause($launchResult)->withCategory(LogCategory::forClass(self::class));
            }
            // This is a no-op, because the task engine reports the work is already active,
            // and the scheduler treats it as an overlap skip with a job id of 0.
            return Result::successWithInt(0, 'Launch was a no-op for schedule "' . LogText::name($schedule->scheduleName) . '" (work already active).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $payload = $launchResult->getValue();
        $jobId = is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0;
        return Result::successWithInt($jobId, 'Schedule "' . LogText::name($schedule->scheduleName) . '" launched job #' . $jobId . '.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<list<string>>
     */
    private function resolveTargetPaths(Schedule $schedule): Result
    {
        if ($schedule->targetPaths !== []) {
            /** @var Result<list<string>> $explicit */
            $explicit = Result::successWithArray($schedule->targetPaths, 'Using explicit target paths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $explicit;
        }

        // A scan-family schedule, covering Library Scan, Scan and Update and Force Update
        // Servarr, with no explicit scope resolves to every active library path at launch
        // time, through the scan-all path, so the scope stays fresh as libraries change.
        // Anything else carries no implicit scope.
        if (!$this->taskRegistry->isScanFamily($schedule->taskKey)) {
            /** @var Result<list<string>> $none */
            $none = Result::successWithArray([], 'No target paths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        // This is a scan-family schedule with no explicit scope, so it resolves every
        // active path.
        $pathsResult = $this->libraryRepository->listActivePaths(null)->log($this->resultHandler, __METHOD__);
        if ($pathsResult->isFailure()) {
            return $pathsResult;
        }

        $paths = $pathsResult->getValue();
        if ($paths === []) {
            return $this->noPathRefusal($schedule);
        }

        /** @var Result<list<string>> $resolved */
        $resolved = Result::successWithArray(array_values($paths), 'Resolved active library paths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $resolved;
    }

    /**
     * The refusal of a scan schedule that has no folder to scan. An install with no library yet
     * is not at fault, so its scan schedules pass quietly at debug until a library is added. A
     * library whose every folder is gone is a fault a person fixes, so it warns once, with the
     * schedule's name, which makes it one row on the Events page. The refusal itself is at debug,
     * because the caller logs it too and a second warning would be a second row for one fault.
     *
     * @return Result<list<string>>
     */
    private function noPathRefusal(Schedule $schedule): Result
    {
        $libraries = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($libraries->isSuccess() && $libraries->getValue() === []) {
            return Result::invalidArgumentFailure('No library to scan yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->warning('No active library paths for scan schedule "' . LogText::name($schedule->scheduleName) . '".', LogCategory::forClass(self::class));

        return Result::invalidArgumentFailure('No active library paths to scan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
