<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\ExecutableTaskFactory;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskRunScope;

/**
 * Executes system tasks from the CLI path. It builds the target paths from config, creates
 * a jobs row in the main database, routes to TaskWorkerService::runJob(), and finalizes the
 * job on an unexpected exception.
 */
final class SystemTaskCliExecutor
{
    public function __construct(
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly TaskWorkerService          $taskWorkerService,
        private readonly LoggerInterface            $logger,
        private readonly ResultHandler              $resultHandler,
        private readonly TaskRegistry               $taskRegistry,
        private readonly LaunchOptionSanitizer      $launchOptionSanitizer,
        private readonly ExecutableTaskFactory      $executableTaskFactory,
    ) {}

    /**
     * Why the task refuses these arguments, from its own validate(), or null when it accepts
     * them. It is asked before a job exists, so a mistyped command records no failed task.
     *
     * The options are built as the worker builds them: the task's defaults, then the
     * `--option` values, then the targets.
     *
     * @param string[] $targetPaths
     * @param array<string, mixed> $optionOverrides
     * @param bool $runAll Whether `--run-all` asked for the task's whole scope.
     */
    public function usageError(string $taskKey, array $targetPaths, array $optionOverrides = [], bool $runAll = false): ?string
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return null;
        }

        $created = $this->executableTaskFactory->create($taskKey)->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return null;
        }
        $task = $created->getValue()['task'] ?? null;
        if (!$task instanceof ExecutableTask) {
            return null;
        }

        $options = self::withWholeScope($definition, self::resolvedOptions($definition, $this->launchOptionSanitizer->sanitize($optionOverrides, $definition)), $runAll);
        if ($targetPaths !== []) {
            $options['target_paths'] = $targetPaths;
        }

        $validated = $task->validate(new TaskExecutionContext(0, $taskKey, $options, array_values($targetPaths), null, [], 'cli'));
        if ($validated->isSuccess()) {
            return null;
        }
        // The caller reports the refusal as a usage error, so this copy is debug.
        $validated->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);

        return $validated->getMessage();
    }

    /**
     * Execute a system task via TaskWorkerService.
     *
     * @param string[] $targetPaths
     * @param array<string, mixed> $optionOverrides Parsed `--option key=value` values
     *        at tier 5, which is per-run, so they win. They pass through
     *        LaunchOptionSanitizer as a UI launch does, and the job's `options_json` keeps
     *        them over the task's defaults, so its card shows every option the run used.
     * @param bool $runAll Whether `--run-all` asked for the task's whole scope.
     * @return Result<null>
     */
    public function execute(string $taskKey, array $targetPaths, array $optionOverrides = [], bool $runAll = false): Result
    {
        $this->logger->debug('execute: task=' . $taskKey . ' paths_count=' . count($targetPaths), LogCategory::forClass(self::class));

        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return Result::invalidArgumentFailure('Unknown system task: ' . $taskKey, LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $overrides = $this->launchOptionSanitizer->sanitize($optionOverrides, $definition);
        if ($overrides !== []) {
            $this->logger->debug('Applied --option overrides: '
                . implode(', ', array_keys($overrides)), LogCategory::forClass(self::class));
        }
        $options = self::withWholeScope($definition, self::resolvedOptions($definition, $overrides), $runAll);
        // A scan records the kind it runs, as TaskHandler::launch() records it, so every scan
        // job names its kind and no reader falls back to the task's for a run made here.
        $scanPreset = $definition->getScanPreset();
        if ($scanPreset !== null) {
            $options['scan_gates'] = $scanPreset;
        }

        // The run is this process's own from the start, so it is made at `starting`, as a claim
        // leaves it, where no drain of the queue takes it and the worker's start accepts it.
        $jobResult = $this->taskJobLifecycleRepository->createJob([
            'preset_snapshots' => [],
            'task_key'        => $taskKey,
            'status'         => 'starting',
            'target_paths'   => $targetPaths,
            'target_summary' => $targetPaths === [] && ($options['run_all'] ?? false) === true ? TaskRunScope::EVERY_LIBRARY : '',
            'trigger_source' => 'cli',
            'options'        => $options,
            'result_snapshot' => $definition->getResultSnapshot(),
            'result_columns' => $definition->getResultColumns(),
        ]);

        if ($jobResult->isFailure()) {
            $this->logger->warning('Failed to create a system task run: ' . $jobResult->getMessage(), LogChannel::CLI);
            $this->resultHandler->log($jobResult, __METHOD__);
            return Result::databaseFailure('Failed to create a task run.')->withCategory(LogCategory::forClass(self::class));
        }

        $jobId = $jobResult->getValue();
        putenv('TASK_JOB_ID=' . $jobId);
        $this->logger->debug(sprintf('Created system task run: id=%d, task=%s', $jobId, $taskKey), LogChannel::CLI);

        try {
            $result = $this->taskWorkerService->runJob($jobId);
            if ($result->isFailure()) {
                $this->logger->warning('System task run ' . $jobId . ' fails: ' . $result->getMessage(), LogChannel::CLI);
                $this->resultHandler->log($result, __METHOD__);
                return Result::runtimeFailure('Task worker reported failure.')->withCategory(LogCategory::forClass(self::class));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('System task run ' . $jobId . ' throws an unexpected exception: ' . $e->getMessage(), LogChannel::CLI);
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', $e->getMessage())
                ->log($this->resultHandler, __METHOD__);
            return Result::runtimeFailure('Unexpected exception: ' . $e->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // The worker closes a job that ended with errors as a run that ended, because its drain
        // goes on. The command line runs this one job and reports how it ended.
        $failure = $this->taskJobLifecycleRepository->storedFailure($jobId);
        if ($failure !== null) {
            return Result::runtimeFailure($failure, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('System task completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The options the run uses: the task's defaults under the sanitized `--option` values,
     * the merge the worker makes from the job.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function resolvedOptions(TaskDefinition $definition, array $overrides): array
    {
        $options = [];
        foreach ($definition->getDefaultOptions() as $key => $value) {
            $options[(string) $key] = $value;
        }

        return array_merge($options, $overrides);
    }

    /**
     * The options with `run_all` on when `--run-all` asked for the whole scope and the task
     * reads its scope from it. It lands past the sanitizer, as TaskHandler puts it on a launch.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function withWholeScope(TaskDefinition $definition, array $options, bool $runAll): array
    {
        if ($runAll && $definition->takesRunAll()) {
            $options['run_all'] = true;
        }

        return $options;
    }
}
