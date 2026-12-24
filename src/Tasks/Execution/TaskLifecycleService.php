<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Background\WorkPauseReason;
use App\Core\Files\EndedOutputTemps;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\InPlaceEdit;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\SessionMembers;
use App\Core\Process\WindowsConsoleStop;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Jobs\PlanEntryDraft;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\StoppedRunLog;
use App\Tasks\Plans\PlanInterface;
use App\Tasks\Plans\PlanReadInPagesInterface;
use App\Tasks\Plans\PlanValidation;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\User\Convert\EditTracks;

/**
 * Single source of truth for the run/stop/retry lifecycle of a task job.
 *
 * The web UI, in {@see \App\Web\Controllers\TasksController}, the public API, in
 * {@see \App\Web\Api\V1\Controllers\JobsController}, and the hooks, in
 * {@see \App\Web\Controllers\TriggerHookController}, all delegate here, so the entry
 * points cannot drift. Launch orchestration lives in {@see TaskHandler}, and this facade
 * delegates to it and owns the cancel and retry orchestration, including worker-process
 * termination.
 */
class TaskLifecycleService
{
    /** The origin of a run a person starts in the app, as a Retry or a Run for Real is. */
    public const string PERSON = 'manual';

    /**
     * The origin of a Read Detailed MediaInfo and Run Again, a person's run that reads the
     * Detailed MediaInfo of each file that waits for it before it acts on the file.
     */
    public const string READ_DETAILED_AND_RETRY = 'read-detailed-retry';

    public function __construct(
        private readonly TaskHandler                $taskHandler,
        private readonly TaskJobRepository          $taskJobRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly TaskFileHistoryRepository $taskFileHistoryRepository,
        private readonly SessionMembers    $sessionMembers,
        private readonly TaskRegistry $taskRegistry,
        private readonly StoppedRunLog $stoppedRunLog,
        private readonly StoppedRunEvent $stoppedRunEvent,
        private readonly ProviderLaneStateRepository $providerLaneStates,
        private readonly ?TrackEditLaunchPlanner $trackEditLaunchPlanner = null,
        private readonly ?EndedOutputTemps $endedOutputs = null,
        private readonly ?DryRunFoundFiles $foundFiles = null,
        /** Where a retry of a run whose plan is read in pages copies its entries, see {@see PlanEntryDraft::fromRun()}. Optional for the tests that build the service without it, and the container names it. */
        private readonly ?PlanEntryDraft $planDraft = null,
        private readonly WorkPause $pause = new WorkPause(),
        /** Reads which of the run's values nobody chose. Optional for the tests that build the service without it, and the container names it. */
        private readonly ?RepeatedRunOptions $repeatedOptions = null,
    ) {}

    /**
     * Launch a task, delegating to {@see TaskHandler::launch()}. It is kept on the facade so
     * a caller has one lifecycle collaborator to inject.
     *
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launch(array $input): Result
    {
        return $this->taskHandler->launch($input);
    }

    /**
     * Launch a task that may not start until `$delaySeconds` have passed, delegating to
     * {@see TaskHandler::launchDelayed()}. A directory webhook is the caller.
     *
     * @param array<string, mixed> $input
     * @return Result<mixed>
     */
    public function launchDelayed(array $input, int $delaySeconds): Result
    {
        return $this->taskHandler->launchDelayed($input, $delaySeconds);
    }

    /**
     * Re-run a finished or failed job with the same task, preset and target paths.
     *
     * The new run records the one it retries and `$origin`, where the retry came from: `manual`
     * for a person in the app, `external` for an API call. A successful launch marks the
     * retried run reviewed, see {@see reviewRetriedRun()}.
     *
     * @return Result<mixed> The launch payload (job_id, status, …) on success.
     */
    public function retry(int $jobId, string $origin = self::PERSON): Result
    {
        if ($jobId < 1) {
            return Result::invalidArgumentFailure('Invalid task run ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var TaskJob $job */
        $job = $jobResult->getValue();
        // A plan whose task reads it in pages is copied a row at a time into the draft of this request,
        // so the retry of a move of 200,000 files holds none of its entries.
        $planClass = $this->taskRegistry->get($job->taskKey)?->getPlanClass();
        $planInPages = $job->hasPlan && $this->planDraft !== null && $job->targetPaths !== [] && is_a($planClass ?? '', PlanReadInPagesInterface::class, true);
        $given = $job->readInputs($planInPages);
        if ($given->isFailure()) {
            return $given->log($this->resultHandler, __METHOD__);
        }
        $drafted = $planInPages && $this->planDraft !== null ? $this->planDraft->fromRun($jobId)->log($this->resultHandler, __METHOD__) : Result::successWithInt(0);
        if ($drafted->isFailure()) {
            return $drafted;
        }
        $planInPages = $planInPages && $drafted->getValue() > 0;
        $plan = match (true) {
            !$job->hasPlan => Result::successWithArray([]),
            $planInPages => Result::successWithArray($job->planChoices()),
            default => $this->planAgainFromDetailedReads($job, $job->plan(), !TaskExecutionContext::isPersonOrScheduleSource($origin)),
        };
        if ($plan->isFailure()) {
            return $plan->log($this->resultHandler, __METHOD__);
        }
        // A real run that names its dry run reads the dry run's list again, so a retry once the task
        // history cleared that list is refused as the Run for Real button refuses it.
        $kept = $this->dryRunListKept($job);
        if ($kept->isFailureOrNoOp()) {
            return $kept->log($this->resultHandler, __METHOD__);
        }

        $launch = $this->taskHandler->launch([
            'preset_ids'      => [],
            'task_key'         => $job->taskKey,
            'target_paths'    => $job->targetPaths,
            'run_all'         => $job->runsWholeScope(),
            'scan_gates'      => $job->scanGates(),
            'trigger_source'  => $origin,
            'origin'          => $origin,
            // Preserve the per-run overrides, such as an API call's options, so a retried
            // job behaves the same way. The launch whitelist re-sanitizes them.
            'options'         => $this->sameFileSource($job, $origin, $this->wholeRunRetryOptions($job)),
            'plan'            => $plan->getValue(),
            ...($planInPages ? ['plan_from_draft' => true] : []),
            'retry_of_job_id' => $jobId,
            TaskJob::RUN_AGAIN_OPTION => true,
        ] + ($job->foundByDryRun() > 0 ? [
            TaskJob::FOUND_BY_DRY_RUN_OPTION => $job->foundByDryRun(),
            'target_summary' => $job->targetSummary,
        ] : []))->asAnswer()->log($this->resultHandler, __METHOD__);
        $this->reviewRetriedRun($jobId, $launch);

        return $launch;
    }

    /**
     * Whether the dry run a real run names still keeps the list of files it found, or the refusal
     * that says why it does not. A run that names no dry run passes.
     *
     * @return Result<mixed>
     */
    private function dryRunListKept(TaskJob $job): Result
    {
        if ($job->foundByDryRun() < 1 || $this->foundFiles === null) {
            return Result::success();
        }
        $dryRun = $this->taskJobRepository->getById($job->foundByDryRun())->log($this->resultHandler, __METHOD__);
        if ($dryRun->isFailure()) {
            return Result::fileNotFoundFailure('Dry run #' . $job->foundByDryRun() . ', whose files this run took, is no longer in the task history.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        /** @var TaskJob $source */
        $source = $dryRun->getValue();

        return $this->foundFiles->countsFor($source, time());
    }

    /**
     * Launches a dry run's scope and options with dry run disabled. The new run names the dry
     * run it carries out, and its banner says which File List Source it kept. A launch that
     * folded into a job already queued names the dry run on that job, as a retry does.
     *
     * With `$foundFiles`, the real run takes only the files a finished dry run found, which
     * {@see DryRunFoundFiles} reads, in place of its whole scope, with the plan entries of those
     * files, and the answer counts them in `found_files`. The task checks each file again, so a
     * file that changed since the dry run is handled as it is now. Either way a dry run runs for
     * real once.
     *
     * A dry run that still waits or works is stopped as {@see cancel()} stops it, once the real
     * run has launched, so a launch the task is refused leaves the dry run running. The real run
     * takes the dry run's whole scope and plan, so it changes the files the dry run had not
     * reached yet too, and the answer says the dry run was stopped with `stopped_dry_run`. A
     * dry run already asked to stop runs nothing for real.
     *
     * @return Result<mixed>
     */
    public function runForReal(int $jobId, bool $foundFiles = false): Result
    {
        if ($jobId < 1) {
            return Result::invalidArgumentFailure('Invalid task run ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return $jobResult;
        }
        $job = $jobResult->getValue();
        $given = $job->readInputs();
        if ($given->isFailure()) {
            return $given->log($this->resultHandler, __METHOD__);
        }
        $finished = in_array($job->status, ['completed', 'completed_with_errors'], true);
        $working = JobLifecycle::isUnfinishedStatus($job->status)
            && $job->status !== JobLifecycle::CancelRequested->value
            && $job->cancelRequestedAt === null;
        if (!$job->isDryRun() || (!$finished && !$working)) {
            return Result::invalidArgumentFailure('Only a dry run that waits, works, or completed can run for real.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($foundFiles && !$finished) {
            return Result::invalidArgumentFailure('Dry run #' . $jobId . ' has not finished, so it can run for real only on every file.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        // A dry run is run for real once, so a second press or a second tab answers with the
        // real run it already has. The job's insert refuses a second one too, for two presses
        // that both pass this read at once.
        $realRuns = $this->taskJobRepository->realRunIdsOf($jobId)->log($this->resultHandler, __METHOD__);
        if ($realRuns->isFailure()) {
            return $realRuns;
        }
        $realRunIds = $realRuns->getValue();
        if ($realRunIds !== []) {
            return Result::invalidArgumentFailure(TaskJobLifecycleRepository::alreadyRunForReal(Cast::toInt(reset($realRunIds)), $jobId), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $options = $this->sameFileSource($job, self::PERSON, array_replace($this->relaunchOptions($job), ['dry_run' => false]));
        $input = $foundFiles ? $this->foundFilesInput($job) : $this->wholeScopeInput($job);
        if ($input->isFailureOrNoOp()) {
            return $input->log($this->resultHandler, __METHOD__);
        }
        $scope = $input->getValue();

        $launch = $this->taskHandler->launch(array_filter([
            'preset_ids' => [],
            'task_key' => $job->taskKey,
            'target_paths' => $scope['target_paths'] ?? [],
            'run_all' => $scope['run_all'] ?? null,
            'scan_gates' => $job->scanGates(),
            'trigger_source' => self::PERSON,
            'origin' => self::PERSON,
            'options' => $options,
            'plan' => $scope['plan'] ?? [],
            'plan_from_draft' => $scope['plan_from_draft'] ?? null,
            'real_run_of_job_id' => $jobId,
            TaskJob::FOUND_BY_DRY_RUN_OPTION => $scope[TaskJob::FOUND_BY_DRY_RUN_OPTION] ?? null,
            'target_summary' => $scope['target_summary'] ?? null,
        ], static fn(mixed $value, string $key): bool => !in_array($key, ['run_all', 'plan_from_draft', TaskJob::FOUND_BY_DRY_RUN_OPTION, 'target_summary'], true) || $value !== null, ARRAY_FILTER_USE_BOTH))->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            return $launch;
        }
        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        if ($foundFiles) {
            $payload['found_files'] = Cast::toInt($scope['files'] ?? 0);
            // The count the button showed, in the task's own unit, as "2 title folders".
            $payload['found_label'] = ($this->taskRegistry->get($job->taskKey)?->getResultWording() ?? new TaskResultWording())
                ->forUnit($job->reportUnit)
                ->items($job->reportUnit->groupsFiles() ? Cast::toInt($scope['units'] ?? 0) : $payload['found_files']);
            $payload['task_key'] = $job->taskKey;
            // A run that reads the found files by reference names none, so an open table's rows
            // take their state from the run's events as it reaches them, as a run over a library does.
            $byReference = Cast::toInt($scope[TaskJob::FOUND_BY_DRY_RUN_OPTION] ?? 0) > 0;
            $payload['target_paths'] = $byReference ? [] : ($scope['target_paths'] ?? []);
        }
        $realJobId = Cast::toInt($payload['job_id'] ?? 0);
        if ($realJobId > 0 && Cast::toBool($payload['deduplicated'] ?? false)) {
            $this->taskJobLifecycleRepository->recordRealRunOrigin($realJobId, $jobId)
                ->log($this->resultHandler, __METHOD__);
        }
        if ($finished) {
            return $foundFiles ? Result::successWithArray($payload, 'Launched the real run of dry run #' . $jobId . ' on the files it found.')
                ->withCategory(LogCategory::forClass(self::class)) : $launch;
        }

        // The real run stands whether or not the stop goes through, because a dry run left
        // running changes no file, and the stop's own failure is logged where it happens.
        $this->cancel($jobId)->log($this->resultHandler, __METHOD__);
        $payload['stopped_dry_run'] = true;

        return Result::successWithArray($payload, 'Stopped dry run #' . $jobId . ' and launched its real run.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The launch keys of Run for Real on the files a finished dry run found: those files, with
     * the dry run's plan cut to their entries. A task that runs with a plan takes each entry at
     * the path the plan names, so a file that moved since the dry run is reported as gone, as
     * Run for Real reports it, and a task that runs without one takes each file at
     * its path now, which follows a move a scan recorded.
     *
     * @return Result<array<string, mixed>>
     */
    private function foundFilesInput(TaskJob $job): Result
    {
        if ($this->foundFiles === null) {
            return Result::commandFailure(NameMark::fromStars('*Run for Real* on the files a dry run found is not available.'))->withCategory(LogCategory::forClass(self::class));
        }
        $planClass = $this->taskRegistry->get($job->taskKey)?->getPlanClass();
        if ($planClass === null || !is_a($planClass, PlanInterface::class, true) || !$job->hasPlan) {
            // The real run names the dry run, whose found files it reads a page at a time, and keeps
            // its scope as its targets, which its path locks hold.
            $counted = $this->foundFiles->countsFor($job, time());
            if ($counted->isFailureOrNoOp()) {
                return $counted;
            }
            $counts = $counted->getValue();

            return Result::successWithArray([
                'target_paths' => $job->targetPaths,
                'run_all' => $job->runsWholeScope(),
                'plan' => [],
                'files' => $counts['files'],
                'units' => $counts['units'],
                TaskJob::FOUND_BY_DRY_RUN_OPTION => $job->id,
                'target_summary' => self::foundSummary($job, $counts['files']),
            ]);
        }
        $found = $this->foundFiles->filesFor($job, time());
        if ($found->isFailureOrNoOp()) {
            return $found;
        }
        $files = $found->getValue();
        $paths = array_values(array_unique(array_column($files, 'path')));
        $units = count(array_unique(array_filter(array_column($files, 'unit_id'))));
        // A file is found in the plan by its path now or by the path the dry run listed, and the entries of
        // a plan read in pages are copied from the dry run's rows into the draft of this request in SQL.
        $drafted = $this->draftEntriesAt($job, [...array_column($files, 'path'), ...array_column($files, 'listed_path')]);
        if ($drafted !== null) {
            if ($drafted->isFailure()) {
                return $drafted;
            }
            $planPaths = $drafted->getValue();
            foreach ($files as $file) {
                if (!isset($planPaths[PathNormalizer::onDiskKey($file['path'])]) && !isset($planPaths[PathNormalizer::onDiskKey($file['listed_path'])])) {
                    $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);

                    return Result::invalidArgumentFailure('The files dry run #' . $job->id . ' found no longer match its plan, so it can run for real only on every file.', LogLevel::Notice)
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }

            return Result::successWithArray(['target_paths' => array_values($planPaths), 'plan' => $job->planChoices(), 'plan_from_draft' => true, 'files' => count($paths), 'units' => $units]);
        }
        $plan = $job->plan();
        $validated = $planClass::fromArray($plan)->log($this->resultHandler, __METHOD__);
        if ($validated->isFailure()) {
            return $validated;
        }
        $entriesResult = PlanValidation::requireEntries($plan)->log($this->resultHandler, __METHOD__);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }
        // A file is found in the plan by its path now or by the path the dry run listed.
        $fileOf = [];
        foreach ($files as $index => $file) {
            $fileOf[PathNormalizer::onDiskKey($file['path'])] = $index;
            $fileOf[PathNormalizer::onDiskKey($file['listed_path'])] = $index;
        }
        $missing = array_fill_keys(array_keys($files), true);
        $targets = $validated->getValue()->targetPaths();
        $entries = [];
        $planPaths = [];
        foreach (array_values($entriesResult->getValue()) as $position => $entry) {
            $index = $fileOf[PathNormalizer::onDiskKey($targets[$position] ?? '')] ?? null;
            if ($index === null) {
                continue;
            }
            $entries[] = $entry;
            $planPaths[] = $targets[$position] ?? '';
            unset($missing[$index]);
        }
        if ($missing !== []) {
            return Result::invalidArgumentFailure('The files dry run #' . $job->id . ' found no longer match its plan, so it can run for real only on every file.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $plan['entries'] = $entries;
        $replanned = $this->planAgainFromDetailedReads($job, $plan, false)->log($this->resultHandler, __METHOD__);
        if ($replanned->isFailure()) {
            return $replanned;
        }

        return Result::successWithArray(['target_paths' => array_values(array_unique($planPaths)), 'plan' => $replanned->getValue(), 'files' => count($paths), 'units' => $units]);
    }

    /**
     * The launch keys of Run for Real on every file of a dry run: its scope and its plan, whose entries a
     * plan read in pages copies from the dry run's rows into the draft of this request in SQL, so the
     * request never reads the plan of a move of 200,000 files whole.
     *
     * @return Result<array<string, mixed>>
     */
    private function wholeScopeInput(TaskJob $job): Result
    {
        $input = ['target_paths' => $job->targetPaths, 'run_all' => $job->runsWholeScope()];
        $drafted = $this->planInPages($job) && $this->planDraft !== null ? $this->planDraft->fromRun($job->id)->log($this->resultHandler, __METHOD__) : null;
        if ($drafted?->isFailure() === true) {
            return $drafted;
        }

        return Result::successWithArray($drafted !== null && $drafted->getValue() > 0
            ? $input + ['plan' => $job->planChoices(), 'plan_from_draft' => true]
            : $input + ['plan' => $job->plan()]);
    }

    /** Whether the run's plan is read in pages, so a launch from it copies its entries from its rows. */
    private function planInPages(TaskJob $job): bool
    {
        return $job->hasPlan && $this->planDraft !== null && is_a($this->taskRegistry->get($job->taskKey)?->getPlanClass() ?? '', PlanReadInPagesInterface::class, true);
    }

    /**
     * Copies the entries of the run's plan at `$paths` from its rows into the draft of this request, for a
     * run whose plan is read in pages, and gives the path of each entry it copied by the key it is found
     * by, or null for a run whose plan is not read in pages, which the caller reads whole as before.
     *
     * @param list<string> $paths
     * @return Result<array<string, string>>|null
     */
    private function draftEntriesAt(TaskJob $job, array $paths): ?Result
    {
        if (!$this->planInPages($job) || $this->planDraft === null) {
            return null;
        }
        $given = $job->readInputs(true);
        if ($given->isFailure()) {
            return $given;
        }
        $copied = $this->planDraft->fromRunAt($job->id, array_values(array_map(PathNormalizer::onDiskKey(...), $paths)))->log($this->resultHandler, __METHOD__);

        return $copied->isFailure() ? $copied : $this->planDraft->paths()->log($this->resultHandler, __METHOD__);
    }

    /** How the scope of a real run on the files a dry run found reads where a run's scope is named. */
    private static function foundSummary(TaskJob $dryRun, int $files): string
    {
        return CountFormatter::withNoun($files, 'file', 'files') . ' that dry run #' . $dryRun->id . ' found';
    }

    /**
     * The options Edit Options opens a dry run's Run Task dialog with, and the options its new
     * run starts from: the dry run's own options as a person's repeat of it carries them, with
     * Dry Run on. The dialog sends back only the options it shows, so an option it never shows,
     * such as the table view a view's dry run read or the File List Source {@see sameFileSource()}
     * sets, reaches the new run from here.
     *
     * @return array<string, mixed>
     */
    public function editableOptions(TaskJob $job): array
    {
        return array_replace($this->sameFileSource($job, self::PERSON, $this->relaunchOptions($job)), ['dry_run' => true]);
    }

    /**
     * Launches the run Edit Options starts from a dry run: a person's run of the dry run's task
     * over `$targetPaths`, the dry run's files and folders that still exist, with the dialog's
     * `$options` over {@see editableOptions()} and the dry run's whole scope when it covered one.
     * Edit Tracks takes `$presetIds` and plans its files again, because the options it changes
     * change the plan, and no other task the dialog starts carries a plan.
     *
     * The dry run keeps its rows and its own Run for Real. One that still waits or works is
     * stopped as {@see cancel()} stops it once the new run has launched, because the two would
     * read the same files, and the answer says so with `stopped_dry_run`.
     *
     * @param list<string> $targetPaths
     * @param array<string, mixed> $options
     * @param list<int> $presetIds
     * @return Result<mixed>
     */
    public function runWithEditedOptions(TaskJob $job, array $targetPaths, array $options, array $presetIds, bool $firstScanAcknowledged): Result
    {
        $working = JobLifecycle::isUnfinishedStatus($job->status)
            && $job->status !== JobLifecycle::CancelRequested->value
            && $job->cancelRequestedAt === null;
        $launch = $this->taskHandler->launch([
            'preset_ids' => $this->isEditTracks($job) ? $presetIds : [],
            'task_key' => $job->taskKey,
            'target_paths' => $targetPaths,
            'run_all' => $job->runsWholeScope(),
            'scan_gates' => $job->scanGates(),
            'trigger_source' => self::PERSON,
            'origin' => self::PERSON,
            'options' => array_replace($this->editableOptions($job), $options),
            TaskFirstScanGate::NOTICE_INPUT => true,
            TaskFirstScanGate::ACKNOWLEDGED_INPUT => $firstScanAcknowledged,
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp() || !$working) {
            return $launch;
        }
        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        if (Cast::toInt($payload['job_id'] ?? 0) < 1) {
            // A first-scan notice launched nothing yet, so the dry run goes on until the person answers it.
            return $launch;
        }

        // The new run stands whether or not the stop goes through, and the stop's own failure is
        // logged where it happens.
        $this->cancel($job->id)->log($this->resultHandler, __METHOD__);
        $payload['stopped_dry_run'] = true;

        return Result::successWithArray($payload, 'Stopped dry run #' . $job->id . ' and launched the run with its edited options.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Run a job's task again over only the files it failed, all of them or the given ones,
     * with the same options.
     *
     * The task monitor's Retry buttons call it. Running the whole scope again would redo
     * every file that already succeeded, which is what the plain {@see retry()} does.
     *
     * @param list<int> $mediaFileIds Empty for every failed file of the job.
     * @return Result<mixed> The launch payload with `retried_files` added, or a no-op when
     *         nothing failed.
     */
    public function retryFailedFiles(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->retryFileSubset($jobId, $mediaFileIds, 'failed');
    }

    /**
     * Relaunches only files withheld by a file-use check with their saved plan and options.
     * @param list<int> $mediaFileIds
     * @return Result<mixed>
     */
    public function retryDeferredFiles(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->retryFileSubset($jobId, $mediaFileIds, 'deferred');
    }

    /**
     * Retry Blocked: runs a job's task again over its blocked files alone, all of them or the given
     * ones, with the same options. A file is blocked when its reason is one the task declares
     * blocked, such as a model that is not installed, so a retry once the cause is mended runs the
     * files the cause kept, and a retry while it is still missing stops at the start of the run.
     *
     * @param list<int> $mediaFileIds Empty for every blocked file of the job.
     * @return Result<mixed>
     */
    public function retryBlockedFiles(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->retryFileSubset($jobId, $mediaFileIds, 'blocked');
    }

    /**
     * Read Detailed MediaInfo and Run Again: runs a job's task again over the files it left out
     * because they wait for their Detailed MediaInfo, all of them or the given ones, with the
     * same options. The new run reads each file's Detailed MediaInfo before it acts on the file,
     * as a run a trigger starts does, so no file joins a batch before its MediaInfo is read.
     *
     * @param list<int> $mediaFileIds Empty for every file of the job that waits.
     * @return Result<mixed> The launch payload with `retried_files` and `reads_detailed_mediainfo`
     *         added, or a no-op when no file waits.
     */
    public function readDetailedMediaInfoAndRetry(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->retryFileSubset($jobId, $mediaFileIds, 'detailed');
    }

    /**
     * Launches a retry over one recorded result subset: the `failed` files, the `deferred` ones,
     * the deferred ones that wait for their `detailed` MediaInfo, or the `blocked` ones.
     *
     * @param list<int> $mediaFileIds
     * @param 'failed'|'deferred'|'detailed'|'blocked' $kind
     * @return Result<mixed>
     */
    private function retryFileSubset(int $jobId, array $mediaFileIds, string $kind): Result
    {
        if ($jobId < 1) {
            return Result::invalidArgumentFailure('Invalid task run ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var TaskJob $job */
        $job = $jobResult->getValue();

        $pathsResult = (match ($kind) {
            'deferred' => $this->taskFileHistoryRepository->getDeferredFilePathsForJob($jobId, $mediaFileIds),
            'detailed' => $this->taskFileHistoryRepository->getDetailedMediaInfoWaitPathsForJob($jobId, $mediaFileIds),
            'failed' => $this->taskFileHistoryRepository->getFailedFilePathsForJob($jobId, $mediaFileIds),
            'blocked' => $this->taskFileHistoryRepository->getBlockedFilePathsForJob($jobId, $this->taskRegistry->get($job->taskKey)?->getClassName() ?? '', $mediaFileIds),
        })->log($this->resultHandler, __METHOD__);
        if ($pathsResult->isFailure()) {
            return $pathsResult;
        }
        $paths = $pathsResult->getValue();
        if ($paths === []) {
            return Result::noOp($kind === 'detailed'
                ? 'Task #' . $jobId . NameMark::fromStars(' has no files that wait for their *Detailed MediaInfo*.')
                : 'Task #' . $jobId . ' has no ' . $kind . ' files to retry.')->withCategory(LogCategory::forClass(self::class));
        }
        $origin = $kind === 'detailed' ? self::READ_DETAILED_AND_RETRY : self::PERSON;

        // The entries of the files of a plan read in pages are copied from the run's rows into the draft of
        // this request in SQL, so a retry of a move of 200,000 files never reads its plan whole.
        $drafted = $this->draftEntriesAt($job, $paths);
        if ($drafted !== null) {
            if ($drafted->isFailure()) {
                return $drafted->log($this->resultHandler, __METHOD__);
            }
            $missing = array_diff_key(array_flip(array_map(PathNormalizer::onDiskKey(...), $paths)), $drafted->getValue());
            if ($missing !== []) {
                $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);

                return Result::invalidArgumentFailure('The files no longer match the plan of task #' . $job->id . ', so they cannot be retried.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
            $plan = $job->planChoices();
        } else {
            $planResult = $this->planForPaths($job, $paths)->log($this->resultHandler, __METHOD__);
            if ($planResult->isFailure()) {
                return $planResult;
            }
            $replanned = $this->planAgainFromDetailedReads($job, $planResult->getValue(), $kind === 'detailed')->log($this->resultHandler, __METHOD__);
            if ($replanned->isFailure()) {
                return $replanned;
            }
            $plan = $replanned->getValue();
        }

        $launch = $this->taskHandler->launch([
            'preset_ids'      => [],
            'task_key'         => $job->taskKey,
            'target_paths'    => $paths,
            'scan_gates'      => $job->scanGates(),
            'trigger_source'  => $origin,
            'origin'          => $origin,
            'options'         => $this->relaunchOptions($job),
            'plan'            => $plan,
            ...($drafted !== null ? ['plan_from_draft' => true] : []),
            'retry_of_job_id' => $jobId,
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            if ($drafted !== null) {
                $this->planDraft?->discard()->log($this->resultHandler, __METHOD__);
            }
            return $launch;
        }
        $this->reviewRetriedRun($jobId, $launch);

        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        $payload['retried_files'] = count($paths);
        $payload['reads_detailed_mediainfo'] = $kind === 'detailed';
        $payload['task_key'] = $job->taskKey;
        $payload['target_paths'] = $paths;

        return Result::successWithArray($payload, $kind === 'detailed'
            ? NameMark::fromStars('Reading the *Detailed MediaInfo* of ') . count($paths) . ' files of task #' . $jobId . ' and running the task on them again.'
            : 'Retrying ' . count($paths) . ' ' . $kind . ' files of task #' . $jobId . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks the retried run reviewed once its retry launched, with the source `retry`.
     *
     * A run reviewed earlier keeps its first source, and a run that is not an error is left
     * as it is, both by {@see TaskJobRepository::setReviewed()}. A retry that folded into a
     * job already queued names its origin on that job. The mark is side work, so a failed
     * write is logged and the launch still stands.
     *
     * @param Result<mixed> $launch
     */
    private function reviewRetriedRun(int $sourceJobId, Result $launch): void
    {
        if ($launch->isFailureOrNoOp()) {
            return;
        }
        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        $retryJobId = Cast::toInt($payload['job_id'] ?? 0);
        if ($retryJobId > 0 && Cast::toBool($payload['deduplicated'] ?? false)) {
            $this->taskJobLifecycleRepository->recordRetryOrigin($retryJobId, $sourceJobId)
                ->log($this->resultHandler, __METHOD__);
        }

        $reviewed = $this->taskJobRepository->setReviewed([$sourceJobId], true, ReviewSource::Retry)
            ->log($this->resultHandler, __METHOD__);
        if ($reviewed->isFailure() || $reviewed->getValue() === 0) {
            return;
        }
        $this->mercurePublisher->publishJobsMutated(TaskJobsMutatedEvent::reviewed($reviewed->getValue(), true))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The options a whole-run retry launches with. A finder checks every file again,
     * because it changes nothing, and skipping the files it already checked would leave the
     * new run reporting nothing about them.
     *
     * @return array<string, mixed>
     */
    private function wholeRunRetryOptions(TaskJob $job): array
    {
        $options = $this->relaunchOptions($job);
        if ($this->taskRegistry->get($job->taskKey)?->getResultProfile() === TaskResultProfile::Finder) {
            $options['skip_processed'] = false;
        }
        return $options;
    }

    /**
     * `$options` for a run from `$origin` that repeats `$job` over its folders, so the new run
     * finds its files where `$job` did. Automatic reads the library for a person's run and
     * walks the disk for any other, so a person's repeat of a `$job` that a trigger, an API
     * call, a script or the app started on Automatic passes Disk on. A File List Source the options
     * name already wins, and a repeat that starts the way `$job` did reads Automatic alike.
     *
     * An API call's repeat of a person's run on Automatic walks the disk, as every API run
     * does, which finds every file the library lists and any no scan has read yet.
     *
     * The job's origin answers, and V191 gave every earlier run one from its trigger source.
     * A run that repeats this one copies Disk on with the other options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function sameFileSource(TaskJob $job, string $origin, array $options): array
    {
        $definition = $this->taskRegistry->get($job->taskKey);
        if ($definition === null || !array_key_exists('file_source', LaunchOptionSanitizer::fieldsByKey($definition))) {
            return $options;
        }
        $chosen = FileSource::normalize(Cast::toString($options['file_source'] ?? '')) ?? FileSource::AUTOMATIC;
        if ($chosen !== FileSource::AUTOMATIC
            || TaskExecutionContext::isPersonOrScheduleSource($job->origin)
            || !TaskExecutionContext::isPersonOrScheduleSource($origin)) {
            return $options;
        }
        $options['file_source'] = FileSource::DISK;

        return $options;
    }

    /** @return array<string, mixed> */
    private function relaunchOptions(TaskJob $job): array
    {
        // A whole-scope run carries `run_all` and a scan carries `scan_gates` as launch keys,
        // which the launch writes back onto the job, so the option sanitizer never sees them.
        // A new run of these options reads the defaults that changed since the run was saved,
        // as a run that waited in the queue does.
        $options = $this->repeatedOptions?->of($job) ?? RepeatedRunOptions::atThisVersion($job, $this->taskRegistry);
        if ($job->taskKey === $this->taskRegistry->keyFor(EditTracks::class)) {
            // The saved plan holds the executable edits. Recipes are launch-time metadata.
            unset($options['track_recipes']);
        }
        return $options;
    }

    /**
     * The job's saved plan with the entries of these paths alone, in plan order, or an empty
     * plan for a task that runs without one. A path the plan has no entry for fails the retry.
     *
     * @param list<string> $paths
     * @return Result<array<string, mixed>>
     */
    private function planForPaths(TaskJob $job, array $paths): Result
    {
        $planClass = $this->taskRegistry->get($job->taskKey)?->getPlanClass();
        if ($planClass === null || !is_a($planClass, PlanInterface::class, true) || (!$job->hasPlan && !$this->isEditTracks($job))) {
            return Result::successWithArray([], 'The task runs without a plan.', LogLevel::Debug);
        }

        $given = $job->readInputs();
        if ($given->isFailure()) {
            return $given->log($this->resultHandler, __METHOD__);
        }
        $plan = $job->plan();
        $validated = $planClass::fromArray($plan)->log($this->resultHandler, __METHOD__);
        if ($validated->isFailure()) {
            return $validated;
        }
        $entriesResult = PlanValidation::requireEntries($plan)->log($this->resultHandler, __METHOD__);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }
        $targets = $validated->getValue()->targetPaths();
        $requested = array_fill_keys(array_map(PathNormalizer::onDiskKey(...), $paths), true);
        $missing = $requested;
        $entries = [];
        foreach (array_values($entriesResult->getValue()) as $position => $entry) {
            $key = PathNormalizer::onDiskKey($targets[$position] ?? '');
            if (!isset($requested[$key])) {
                continue;
            }
            $entries[] = $entry;
            unset($missing[$key]);
        }
        if ($missing !== []) {
            return Result::invalidArgumentFailure(
                $this->isEditTracks($job)
                    ? NameMark::fromStars('Requested files no longer match the saved track-edit plan. Open *Edit Tracks* to create a new plan.')
                    : 'The files no longer match the plan of task #' . $job->id . ', so they cannot be retried.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $plan['entries'] = $entries;
        return Result::successWithArray($plan);
    }

    /**
     * The plan of an Edit Tracks retry, made again from the job's recipes when one of its entries
     * was planned from a fast MediaInfo read, which the worker never applies because it can name the
     * wrong track. Read Detailed MediaInfo and Run Again reads each such file's Detailed MediaInfo
     * before it plans it again, so the run acts on it. Any other plan is kept as it is.
     *
     * @param array<string, mixed> $plan
     * @return Result<array<string, mixed>>
     */
    private function planAgainFromDetailedReads(TaskJob $job, array $plan, bool $readsDetailedFirst): Result
    {
        $entries = is_array($plan['entries'] ?? null) ? $plan['entries'] : [];
        $fastRead = array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && ($entry['fast_read'] ?? false) === true);
        if ($fastRead === [] || !$this->isEditTracks($job)) {
            return Result::successWithArray($plan, 'The plan is kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $recipes = $job->taskOptions()['track_recipes'] ?? null;
        if ($this->trackEditLaunchPlanner === null || !is_array($recipes) || $recipes === []) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Tabularr planned these files before their *Detailed MediaInfo* was read, so run *Edit Tracks* on them again.'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $presets = [];
        foreach (array_values($recipes) as $position => $recipe) {
            if (is_array($recipe)) {
                $presets[] = new TaskPreset(0, 'Preset ' . ($position + 1), $job->taskKey, null, ['track_recipe' => $recipe], '', '', null, null);
            }
        }
        $ids = array_values(array_filter(array_map(static fn(mixed $entry): int => is_array($entry) ? Cast::toInt($entry['media_file_id'] ?? 0) : 0, $entries), static fn(int $id): bool => $id > 0));
        $compiled = $this->trackEditLaunchPlanner->compile($presets, $ids, readsDetailedFirst: $readsDetailedFirst, runOptions: $job->taskOptions());

        return $compiled->isFailure()
            ? $compiled
            : Result::successWithArray($compiled->getValue()->plan, 'Planned the files again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function isEditTracks(TaskJob $job): bool
    {
        return $job->taskKey === $this->taskRegistry->keyFor(EditTracks::class);
    }

    /**
     * Request cancellation of a job, terminating its worker process when one is alive and
     * force-finalizing the states that cannot self-cancel: a queued job, and a ghost job
     * whose worker already died. A stop that leaves a started run's worker gone starts the
     * runs that wait through {@see TaskHandler::startWaitingRuns()}, because that worker
     * chains into no next run.
     *
     * While Optimize Databases compacts a database, no cancel can be stored, because it writes the run in the main
     * database and its line on the Events page in runtime.db. Its own run is ended first then, because
     * SQLite takes a compaction back when its process ends and the database takes writes again. The run of
     * another task goes on, and the failure, whose reason is {@see WorkPauseReason::DatabaseCompaction}, says so.
     *
     * @return Result<array<string, mixed>> Structured status the callers shape into JSON.
     */
    public function cancel(int $jobId): Result
    {
        if ($jobId < 1) {
            return Result::invalidArgumentFailure('Invalid task run ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var TaskJob $job */
        $job = $jobResult->getValue();
        $currentStatus = $job->status;
        $worker = $job->worker();
        $workerPid = $worker->pid;
        $this->logger->debug(sprintf('cancel: jobId=%d currentStatus=%s workerPid=%d workerStart=%s', $jobId, $currentStatus, $workerPid, $worker->startMark), LogCategory::forClass(self::class));

        if (JobLifecycle::tryFrom($currentStatus)?->isTerminal()) {
            return Result::successWithArray([
                'status'           => $currentStatus,
                'already_terminal' => true,
                'message'          => 'Task is already ' . $currentStatus . '.',
            ], 'Job already terminal.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->pause->isCompactedBy($workerPid)) {
            $this->terminateProcess($worker, $job->startedOnTheCommandLine());
        } elseif ($this->pause->reason() === WorkPauseReason::DatabaseCompaction && !$this->pause->takesWrites(true)) {
            return Result::runtimeFailure('Tabularr is compacting its database, so it cannot cancel this task until that has finished. The task goes on. Press ' . NameMark::of('Cancel Task') . ' again in a few minutes.', LogLevel::Notice)
                ->withFailureReason(WorkPauseReason::DatabaseCompaction)->withCategory(LogCategory::forClass(self::class));
        }

        // An earlier cancel went unheeded, so this force-finalizes immediately.
        if ($job->cancelRequestedAt !== null) {
            $this->logger->verbose('Force-canceling job #' . $jobId . ' because its earlier cancellation request was not completed.', LogCategory::forClass(self::class));
            $forced = $this->taskJobLifecycleRepository->forceCancelFinalize($jobId, 'Force-canceled after unheeded cancel request.')
                ->log($this->resultHandler, __METHOD__);
            // A worker that is gone kept its lines in memory, so its live log is what is kept. A
            // worker still alive saves its own log when it ends.
            $freedItsWorker = false;
            if (self::endedTheJob($forced) && self::presenceOf($worker) === ProcessPresence::Gone) {
                $this->removeOutputsOfEndedWorker($jobId, $workerPid);
                $this->forgetLaneStatesOfEndedScans();
                $this->stoppedRunLog->keep($jobId);
                $freedItsWorker = in_array($currentStatus, ['starting', 'running'], true);
                if ($freedItsWorker) {
                    $this->recordStoppedRun($job);
                }
            }
            $this->mercurePublisher->publishJobQueued($jobId, $job->taskKey, 'canceled', $this->storedPercent($jobId, $job), trim((string) $job->latestLogLine))
                ->log($this->resultHandler, __METHOD__);
            // The worker is gone, so it starts no next run, as the stop below says.
            if ($freedItsWorker) {
                $this->taskHandler->startWaitingRuns();
            }
            return Result::successWithArray([
                'status' => 'canceled',
            ], 'Force-canceled job #' . $jobId . '.')->withCategory(LogCategory::forClass(self::class));
        }

        $cancelResult = $this->taskJobLifecycleRepository->requestCancel($jobId)->log($this->resultHandler, __METHOD__);
        if ($cancelResult->isFailure()) {
            return $cancelResult;
        }
        // The run ended between the read above and the request. Its worker drains the queue
        // on one process, so it may already be running the next run, and nothing is signaled.
        // A run the request reached is the last run its worker takes, as
        // TaskWorkerService::runJob() says, so the signal below ends no other run.
        if ($cancelResult->getValue() === 0) {
            $ended = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
            $endedStatus = $ended->isSuccess() ? $ended->getValue()->status : $currentStatus;

            return Result::successWithArray([
                'status'           => $endedStatus,
                'already_terminal' => true,
                'message'          => 'Task is already ' . $endedStatus . '.',
            ], 'Job already terminal.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Only the worker the run recorded is signaled. A pid whose start cannot be confirmed
        // may be another program's, so it is left alone: the request above stops a worker
        // that is the run's own, and a second Cancel ends the run.
        $presence = self::presenceOf($worker);
        if ($presence === ProcessPresence::Running) {
            $terminated = $this->terminateProcess($worker, $job->startedOnTheCommandLine());
            $this->logger->debug('cancel: jobId=' . $jobId . ' terminated=' . ($terminated ? '1' : '0'), LogCategory::forClass(self::class));
            $presence = $worker->presence();
        } elseif ($presence === ProcessPresence::Gone && in_array($currentStatus, ['starting', 'running'], true)) {
            $this->forgetLaneStatesOfEndedScans();
        } elseif ($presence === ProcessPresence::Unconfirmed) {
            $this->logger->notice(sprintf(
                NameMark::fromStars('Did not stop process %d for task run #%d, because Tabularr could not confirm that it is the task\'s worker. The run stops when its worker sees the cancellation, or when *Cancel* is pressed again.'),
                $workerPid,
                $jobId,
            ), LogCategory::forClass(self::class));
        }
        $workerIsAlive = $presence !== ProcessPresence::Gone;
        // A worker the stop ended, or one already gone, never cleaned up after the file it was
        // writing, so its unfinished output is removed now, while the run says no file was changed.
        if (!$workerIsAlive && in_array($currentStatus, ['starting', 'running'], true)) {
            $this->removeOutputsOfEndedWorker($jobId, $workerPid);
        }

        $cancelStatus = 'cancel_requested';
        $isGhostLikeState = in_array($currentStatus, ['starting', 'running'], true) && !$workerIsAlive;
        // The run as its worker left it, read after the worker is gone, because the lines it wrote
        // between the first read and the stop say how far it got.
        $stopped = $isGhostLikeState ? $this->reread($jobId, $job) : $job;
        if ($isGhostLikeState || $currentStatus === 'queued') {
            $reason = $isGhostLikeState ? self::terminatedReason($stopped) : 'Canceled before execution.';
            $this->logger->verbose('Finalizing the cancellation of job #' . $jobId . '. ' . $reason, LogCategory::forClass(self::class));
            $finalized = $this->taskJobLifecycleRepository->forceCancelFinalize($jobId, $reason)
                ->log($this->resultHandler, __METHOD__);
            if ($isGhostLikeState && self::endedTheJob($finalized)) {
                // The worker died holding its log in memory, so the live log is what is kept,
                // once, by the write that ended the job rather than a sweep racing it.
                $this->stoppedRunLog->keep($jobId);
            }
            if ($isGhostLikeState) {
                $this->recordStoppedRun($job);
            } else {
                // requestCancel() already ended the waiting run, so the finalize above changes
                // nothing. A run that never started has a cancel row and no start row.
                $this->recordStoppedRun($job, "Canceled '%s' before it started.", true);
            }
            $cancelStatus = 'canceled';
        }

        // A canceled run's event carries the last line it wrote, such as how many files a purge
        // removed, so the Task Monitor keeps saying how far it got.
        $this->mercurePublisher->publishJobQueued($jobId, $job->taskKey, $cancelStatus, $this->storedPercent($jobId, $job), $cancelStatus === 'canceled' ? trim((string) $stopped->latestLogLine) : null)
            ->log($this->resultHandler, __METHOD__);
        // A worker that is gone chains into no next run, so the runs that wait behind this
        // one, such as the real run Run for Real queues on the dry run's path, start now rather
        // than at the background runner's next sweep.
        if ($isGhostLikeState) {
            $this->taskHandler->startWaitingRuns();
        }

        return Result::successWithArray([
            'status'       => $cancelStatus,
            'worker_pid'   => $workerPid,
            'worker_alive' => $workerIsAlive,
        ], ($cancelStatus === 'canceled' ? 'Canceled job #' : 'Requested cancellation of job #') . $jobId . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the output temp files the ended worker `$workerPid` was handed and never installed
     * or removed, such as the half-written remux of the file Cancel stopped it on, and says so in
     * the log when there were any.
     */
    private function removeOutputsOfEndedWorker(int $jobId, int $workerPid): void
    {
        $removed = $this->endedOutputs?->removeOutputsOf($workerPid);
        if ($removed !== null && $removed->count() > 0) {
            $this->logger->info(sprintf(
                'Removed %s the canceled task run #%d left unfinished.',
                $removed->phrase(),
                $jobId,
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Records the cancel of a run whose worker the stop ended, or that never started, as the
     * worker would have.
     *
     * A worker killed mid-run records nothing, and one that caught the stop signal ends the
     * job without an event. A worker that saw the request and ended the run itself has
     * stored its own row, so this adds none. The sentence takes the task's label. A run
     * meant to have never started records nothing when a worker claimed it first.
     */
    private function recordStoppedRun(TaskJob $job, string $sentence = "Canceled '%s'.", bool $neverStarted = false): void
    {
        $this->stoppedRunEvent->record($job->id, JobLifecycle::Canceled, $sentence, neverStarted: $neverStarted);
    }

    /** @param Result<int> $finalized */
    private static function endedTheJob(Result $finalized): bool
    {
        return $finalized->isSuccess() && $finalized->getValue() > 0;
    }

    /** The percent the job's row holds now, or the one it held before the cancel when it cannot be read. */
    private function storedPercent(int $jobId, TaskJob $before): int
    {
        return $this->taskJobLifecycleRepository->storedPercent($jobId) ?? max(0, min(100, $before->percent));
    }

    /** The job as its row holds it now, or as it was before when the row cannot be read. */
    private function reread(int $jobId, TaskJob $before): TaskJob
    {
        $after = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);

        return $after->isSuccess() ? $after->getValue() : $before;
    }

    /**
     * The closing message of a run whose worker Stop ended, which says how far it got: its
     * percent and the last progress line it wrote, read after the worker is gone.
     */
    private static function terminatedReason(TaskJob $job): string
    {
        $reason = sprintf('Canceled (worker process terminated) at %d%%.', $job->percent);
        $lastLine = trim((string) $job->latestLogLine);

        return $lastLine === '' ? $reason : $reason . ' Last progress: ' . $lastLine;
    }

    /**
     * The presence of a run's worker, read with every probe, and gone for a run that recorded
     * none or recorded one of the version before an update.
     */
    private static function presenceOf(ProcessIdentity $worker): ProcessPresence
    {
        if (!$worker->isSet() || $worker->startMark === ProcessIdentity::EARLIER_VERSION_MARK) {
            return ProcessPresence::Gone;
        }

        return $worker->presenceBySpawning();
    }

    /**
     * Kill a worker process. It returns true when the process was terminated or was already
     * gone, and false when termination failed or the process could not be confirmed.
     *
     * Only the recorded process is signaled: a pid that runs with another start mark is gone
     * already, and one whose mark cannot be read is never signaled, because it may be another
     * program's. A worker that leads its own session has every process it started ended too,
     * including those in a process group of their own, as {@see SessionMembers} describes.
     *
     * A worker that is ended runs no cleanup of its own, so once it is gone the saved rounds of
     * every scan whose process is gone are deleted here, as {@see forgetLaneStatesOfEndedScans()}
     * says. Cancel and a run's time limit both end a worker through this method.
     *
     * On Windows a worker is first asked to stop with a Ctrl+Break of its console, which it takes
     * as a worker on Linux takes the stop signal, unless `$onTheCommandLine` says the run's process
     * is one a person started in a console of their own, whose other programs would take the
     * Ctrl+Break too. Such a run reads the cancel between two groups and ends itself after it
     * writes what it holds, so it is given as long as a worker that was asked, and ended only
     * after that.
     */
    public function terminateProcess(ProcessIdentity $worker, bool $onTheCommandLine = false): bool
    {
        $ended = $this->signalWorker($worker, $onTheCommandLine);
        if ($ended) {
            $this->forgetLaneStatesOfEndedScans();
        }

        return $ended;
    }

    /**
     * Deletes the saved rounds that the metadata provider lanes of a scan keep in runtime.db
     * while they wait, for every scan whose process is gone.
     *
     * A scan deletes its own rows when it ends, and the next scan deletes those of a scan that
     * was killed, but a scan that was stopped or ran past its time limit ran neither, so the
     * process that ended it deletes them now rather than leave them until the next scan. Only
     * the rows of a process that is gone are deleted, so a scan that still runs keeps its own.
     */
    private function forgetLaneStatesOfEndedScans(): void
    {
        $this->providerLaneStates->forgetRunsOfEndedScans('')->log($this->resultHandler, __METHOD__);
    }

    /** Signals the worker and its processes, which {@see terminateProcess()} describes. */
    private function signalWorker(ProcessIdentity $worker, bool $onTheCommandLine): bool
    {
        $pid = $worker->pid;
        if ($pid < 1 || $pid === getmypid()) {
            return false;
        }
        $presence = self::presenceOf($worker);
        if ($presence !== ProcessPresence::Running) {
            $this->logger->debug('terminateProcess: pid=' . $pid . ' is ' . LogText::name($presence->name) . ', so nothing is signaled', LogCategory::forClass(self::class));

            return $presence === ProcessPresence::Gone;
        }

        $this->logger->debug('terminateProcess: sending kill signal to pid=' . $pid, LogCategory::forClass(self::class));

        if (function_exists('posix_kill')) {
            // Read before the signal, because the session of a process that is gone cannot be asked.
            $leadsSession = function_exists('posix_getsid') && posix_getsid($pid) === $pid;
            $terminated = $this->terminatePosix($pid);
            if ($leadsSession) {
                $this->endSessionMembers($pid);
            }

            return $terminated;
        }

        if (HostPlatform::current()->isWindows()) {
            if (!$onTheCommandLine && $this->askedToStopOnWindows($worker)) {
                $this->logger->debug('terminateProcess: pid=' . $pid . ' wrote what it held and ended after the Ctrl+Break', LogCategory::forClass(self::class));

                return true;
            }
            if ($onTheCommandLine && $this->endedItselfOnWindows($worker)) {
                $this->logger->debug('terminateProcess: pid=' . $pid . ' read the cancel, wrote what it held, and ended', LogCategory::forClass(self::class));

                return true;
            }
            $ended = WindowsProcessTree::terminate($pid);
            $this->logger->debug('terminateProcess: Windows process tree pid=' . $pid . ($ended ? ' ended' : ' did not end'), LogCategory::forClass(self::class));
            if (!$ended) {
                usleep(SettingsRegistry::TASK_TERMINATE_SIGTERM_GRACE_MICROS);
            }

            return $ended || $worker->presence() === ProcessPresence::Gone;
        }

        $output = shell_exec('kill -15 ' . $pid . ' 2>&1');
        $this->logger->debug('terminateProcess: kill fallback pid=' . $pid . ' output=' . trim((string) $output), LogCategory::forClass(self::class));
        usleep(SettingsRegistry::TASK_TERMINATE_SIGTERM_GRACE_MICROS);
        return $worker->presence() === ProcessPresence::Gone;
    }

    /**
     * Ends every process still in the session `$sessionId` leads: SIGTERM, the grace, then
     * SIGKILL for any that remain.
     */
    private function endSessionMembers(int $sessionId): void
    {
        $members = $this->sessionMembers->of($sessionId);
        if ($members === []) {
            return;
        }
        foreach ($members as $member) {
            @posix_kill($member, 15);
        }
        usleep(SettingsRegistry::TASK_TERMINATE_SIGTERM_GRACE_MICROS);
        $remaining = $this->sessionMembers->of($sessionId);
        foreach ($remaining as $member) {
            @posix_kill($member, 9);
        }
        $this->logger->debug(self::endedOutsideLine(count($members), $sessionId, count($remaining)), LogCategory::forClass(self::class));
    }

    /**
     * Sends the worker `$pid` {@see RunStopSignal}, waits for it to end as {@see endsInTime()} does, and
     * says whether it ended. A worker that is busy in a system call takes the signal at once, and one
     * that has nothing to write ends at once too.
     */
    private function askedToStop(int $pid): bool
    {
        $signal = RunStopSignal::number();
        if ($signal === null || !@posix_kill($pid, $signal)) {
            return false;
        }

        return self::endsInTime(static fn(): bool => !ProcessUtils::isAlive($pid));
    }

    /**
     * Waits up to {@see SettingsRegistry::TASK_TERMINATE_STOP_WRITE_GRACE_MICROS} for a worker to end, and
     * says whether it ended. While a run writes into a person's own file where it stands, the worker may
     * be putting that file back, so it gets up to
     * {@see SettingsRegistry::TASK_TERMINATE_IN_PLACE_EDIT_GRACE_MICROS} for that, and the usual time
     * again afterwards to write its results.
     *
     * @param \Closure(): bool $hasEnded
     */
    private static function endsInTime(\Closure $hasEnded): bool
    {
        $until = SettingsRegistry::TASK_TERMINATE_STOP_WRITE_GRACE_MICROS;
        $started = hrtime(true);
        while (!$hasEnded()) {
            $waited = intdiv(hrtime(true) - $started, 1000);
            if ($waited >= $until) {
                if ($waited >= SettingsRegistry::TASK_TERMINATE_IN_PLACE_EDIT_GRACE_MICROS || !InPlaceEdit::isUnderWay()) {
                    return false;
                }
                $until = $waited + SettingsRegistry::TASK_TERMINATE_STOP_WRITE_GRACE_MICROS;
            }
            usleep(SettingsRegistry::TASK_TERMINATE_STOP_WRITE_POLL_MICROS);
        }

        return true;
    }

    /**
     * Sends the worker a Ctrl+Break through {@see WindowsConsoleStop::ask()}, waits for it
     * to end as {@see endsInTime()} does, and says whether it ended. The worker's processes are
     * listed before it is asked, and those still running once it ended are ended after it, because
     * a tool that took the Ctrl+Break and went on would run on with no worker to read it.
     */
    private function askedToStopOnWindows(ProcessIdentity $worker): bool
    {
        $tree = WindowsProcessTree::listed($worker->pid);
        if ($tree === null || !WindowsConsoleStop::ask($worker->pid)) {
            return false;
        }
        if (!self::endsInTime(static fn(): bool => $worker->presence() === ProcessPresence::Gone)) {
            return false;
        }
        WindowsProcessTree::terminateListed($tree);

        return true;
    }

    /**
     * Waits, as {@see endsInTime()} does, for a run a person started in a console to end itself after
     * it reads the cancel, and says whether it ended. The run's processes are listed before
     * the wait, and those still running once it ended are ended after it.
     */
    private function endedItselfOnWindows(ProcessIdentity $worker): bool
    {
        $tree = WindowsProcessTree::listed($worker->pid);
        if ($tree === null) {
            return false;
        }
        if (!self::endsInTime(static fn(): bool => $worker->presence() === ProcessPresence::Gone)) {
            return false;
        }
        WindowsProcessTree::terminateListed($tree);

        return true;
    }

    /** The POSIX half of {@see terminateProcess()}, which signals the worker and its process group. */
    private function terminatePosix(int $pid): bool
    {
        $group = function_exists('posix_getpgid') && posix_getpgid($pid) === $pid
            && $pid !== posix_getpgrp();
        $target = $group ? -$pid : $pid;
        // The worker is asked first, with the signal it writes the results its run holds on and
        // then ends by, and given a moment to do so, so a canceled run keeps every file it
        // finished. Its children, a tool it waits on among them, are ended below either way.
        if ($this->askedToStop($pid)) {
            $this->logger->debug('terminateProcess: pid=' . $pid . ' wrote what it held and ended after the stop signal', LogCategory::forClass(self::class));
            if (!$group) {
                return true;
            }
        }
        // SIGTERM, signal 15, is a graceful shutdown the worker can catch and clean up
        // after.
        if (@posix_kill($target, 15)) {
            $this->logger->debug('terminateProcess: SIGTERM sent to pid=' . $pid, LogCategory::forClass(self::class));
            usleep(SettingsRegistry::TASK_TERMINATE_SIGTERM_GRACE_MICROS); // SIGTERM grace
            $stillAlive = ProcessUtils::isAlive($pid);
            if ($group) {
                // Children can outlive the worker or ignore SIGTERM.
                @posix_kill($target, 9);
            }
            if (!$stillAlive) {
                $this->logger->debug('terminateProcess: pid=' . $pid . ' exited after SIGTERM', LogCategory::forClass(self::class));
                return true;
            }
            // SIGKILL, signal 9, force kills a worker that is still alive.
            $this->logger->warning('terminateProcess: pid=' . $pid . ' still alive after SIGTERM, sending SIGKILL', LogCategory::forClass(self::class));
            @posix_kill($target, 9);
            usleep(SettingsRegistry::TASK_TERMINATE_SIGKILL_GRACE_MICROS); // SIGKILL grace
            $stillAlive = ProcessUtils::isAlive($pid);
            $this->logger->debug('terminateProcess: pid=' . $pid . ' aliveAfterKill=' . ($stillAlive ? '1' : '0'), LogCategory::forClass(self::class));
            return !$stillAlive;
        }

        // EPERM means the signal was refused and the process exists.
        if (function_exists('posix_get_last_error') && posix_get_last_error() === 1) {
            $this->logger->warning('terminateProcess: no permission to signal pid=' . $pid, LogCategory::forClass(self::class));
            return false;
        }

        return !ProcessUtils::isAlive($pid);
    }

    /** The line of the processes a worker started outside its process group that its stop ended. */
    private static function endedOutsideLine(int $processes, int $sessionId, int $killed): string
    {
        return sprintf(
            'terminateProcess: ended %s the worker pid=%d started outside its process group, and ended %s with SIGKILL.',
            CountFormatter::withNoun($processes, 'process', 'processes'),
            $sessionId,
            CountFormatter::format($killed),
        );
    }
}
