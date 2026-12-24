<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Convert\EditTracks;

/**
 * Runs a task again for files whose output waits in Staged Files, which Run Again with Other
 * Options and a task's own adjustment, such as Adjust Cuts on a split, start.
 *
 * The new run is a person's run of the staged rows' task over their originals, with the options
 * of the run that staged them under the options the person changed, and it names the rows it
 * replaces, {@see TaskJob::REPLACES_STAGED_OPTION}. The staging skip then lets those files
 * through, and {@see \App\Tasks\Staging\StagedReplacement} rejects an old row only once the new
 * run's output for its file exists, so a run that fails, is stopped, or skips the file leaves the
 * old output and its row as they were.
 *
 * A split whose run was stopped while it installed already sent its original to the trash, and
 * the new run needs the original where it was, so that row is rejected first, which puts the
 * original back and its parts in the trash. The form says so before the person starts the run.
 */
class StagedRerun
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly StagedOutputDecisions  $decisions,
        private readonly TaskJobRepository      $taskJobRepository,
        private readonly TaskRegistry           $taskRegistry,
        private readonly TaskHandler            $taskHandler,
        private readonly MediaFileRepository    $mediaFileRepository,
        private readonly EditDryRunOptions      $editDryRunOptions,
        private readonly ResultHandler          $resultHandler,
        private readonly TaskFirstScanGate      $firstScanGate,
        private readonly RepeatedRunOptions     $repeatedOptions,
    ) {}

    /**
     * What the Run Task dialog opens with for these staged rows: their task, the options of the
     * run that staged the newest of them, their originals as `targets`, Edit Tracks' presets, and
     * the lines the dialog shows above the options.
     *
     * @param list<int> $stagedIds
     * @return Result<array{staged_ids: list<int>, banner: string, task_key: string, options: array<string, mixed>, targets: list<array{type: string, path: string, id?: int}>, scope: string, view_summary: string, preset_ids: list<string>, notices: list<array{message: string, type: string}>}>
     */
    public function form(array $stagedIds): Result
    {
        $read = $this->rerunRows($stagedIds);
        if ($read->isFailure()) {
            return $read;
        }
        ['rows' => $rows, 'definition' => $definition, 'job' => $job] = $read->getValue();

        $notices = [];
        $presetIds = [];
        if ($definition->getClassName() === EditTracks::class) {
            $presets = $this->editDryRunOptions->presetsOf($job)->log($this->resultHandler, __METHOD__);
            if ($presets->isFailure()) {
                return $presets;
            }
            $presetIds = array_map(strval(...), $presets->getValue()['ids']);
            if ($presets->getValue()['unmatched'] > 0) {
                $notices[] = ['message' => 'A preset the staging run used was changed or deleted since, so it is not chosen.', 'type' => 'warning'];
            }
        }
        $stopped = array_values(array_filter($rows, static fn(StagedOutput $row): bool => $row->reviewReason === StagedOutputRepository::INSTALL_UNFINISHED));
        if ($stopped !== []) {
            $notices[] = ['message' => self::stoppedSentence($stopped), 'type' => 'info'];
        }
        $notices[] = ['message' => count($rows) === 1
            ? NameMark::fromStars('The output that waits in *Staged Files* goes to the trash once this run has a new output for its file, and stays when the run fails, is stopped, or skips the file.')
            : NameMark::fromStars('Each output that waits in *Staged Files* goes to the trash once this run has a new output for its file, and stays when the run fails, is stopped, or skips the file.'), 'type' => 'info'];

        $targets = $this->targetsOf($rows)->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return $targets;
        }

        return Result::successWithArray([
            'staged_ids' => array_map(static fn(StagedOutput $row): int => $row->id, $rows),
            'banner' => 'Filled from task run #' . $job->id,
            'task_key' => $definition->getKey(),
            'options' => array_replace($this->optionsOf($job), ['dry_run' => false]),
            'targets' => $targets->getValue(),
            'scope' => '',
            'view_summary' => '',
            'preset_ids' => $presetIds,
            'notices' => $notices,
        ], 'Read the options of the staged files to run again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Starts the run again for these staged rows with the dialog's `$options` over the options of
     * the run that staged them, for Edit Tracks with `$presetIds`, and with `$plan` for a task
     * that takes one, such as the cuts a person set on a split.
     *
     * @param list<int> $stagedIds
     * @param array<string, mixed> $options
     * @param list<int> $presetIds
     * @param array<string, mixed> $plan
     * @return Result<mixed>
     */
    public function launch(array $stagedIds, array $options, array $presetIds = [], array $plan = [], bool $firstScanAcknowledged = false): Result
    {
        $read = $this->rerunRows($stagedIds);
        if ($read->isFailure()) {
            return $read;
        }
        ['rows' => $rows, 'definition' => $definition, 'job' => $job] = $read->getValue();

        $targets = $this->targetsOf($rows)->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return $targets;
        }
        $paths = array_map(static fn(array $target): string => $target['path'], $targets->getValue());

        // The first-scan question starts no run, so a stopped split keeps its row and its original
        // stays where it is until the person answers Run Anyway, which puts it back then.
        $stopped = array_any($rows, static fn(StagedOutput $row): bool => $row->reviewReason === StagedOutputRepository::INSTALL_UNFINISHED);
        if ($stopped && !$firstScanAcknowledged) {
            $pending = $this->firstScanGate->pendingLibraries($definition, $paths);
            if ($pending !== []) {
                return TaskFirstScanGate::noticeAnswer($definition->getKey(), $pending);
            }
        }

        // A stopped split's original is in the trash, and the run needs it back in its folder.
        $replaced = [];
        foreach ($rows as $row) {
            if ($row->reviewReason !== StagedOutputRepository::INSTALL_UNFINISHED) {
                $replaced[] = $row->id;
                continue;
            }
            $putBack = $this->decisions->reject([$row->id], false)->log($this->resultHandler, __METHOD__);
            if ($putBack->isFailure()) {
                return Result::fileSystemFailure(sprintf(
                    'The original of %s could not be put back from the trash, so the task was not run again: %s',
                    LogText::name(basename($row->sourcePath)),
                    ReaderMessage::of($putBack),
                ))->withCategory(LogCategory::forClass(self::class));
            }
        }

        $input = [
            'preset_ids' => $definition->getClassName() === EditTracks::class ? $presetIds : [],
            'task_key' => $definition->getKey(),
            'target_paths' => $paths,
            'trigger_source' => TaskLifecycleService::PERSON,
            'origin' => TaskLifecycleService::PERSON,
            'options' => array_replace($this->optionsOf($job), ['dry_run' => false], $options),
            TaskJob::REPLACES_STAGED_OPTION => $replaced,
            TaskFirstScanGate::NOTICE_INPUT => true,
            TaskFirstScanGate::ACKNOWLEDGED_INPUT => $firstScanAcknowledged,
        ];
        if ($plan !== []) {
            $input['plan'] = $plan;
        }

        return $this->taskHandler->launch($input)->asAnswer()->log($this->resultHandler, __METHOD__);
    }

    /**
     * The rows, their one task, and the run that staged the newest of them, or the refusal of
     * rows that cannot be run again: rows gone, rows of more than one task, a task Run Task does
     * not start, and rows an Accept or their own run is installing now.
     *
     * @param list<int> $stagedIds
     * @return Result<array{rows: non-empty-list<StagedOutput>, definition: TaskDefinition, job: TaskJob}>
     */
    private function rerunRows(array $stagedIds): Result
    {
        $stagedIds = array_values(array_unique(array_filter($stagedIds, static fn(int $id): bool => $id > 0)));
        if ($stagedIds === []) {
            return self::refusal('No staged file was chosen to run again.');
        }
        $rowsResult = $this->stagedOutputs->findMany($stagedIds)->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $rows = $rowsResult->getValue();
        if ($rows === []) {
            return self::refusal(count($stagedIds) === 1
                ? NameMark::fromStars('This file no longer waits in *Staged Files*, because it was accepted or rejected.')
                : NameMark::fromStars('These files no longer wait in *Staged Files*, because they were accepted or rejected.'));
        }
        $taskKeys = array_values(array_unique(array_map(static fn(StagedOutput $row): string => $row->taskKey, $rows)));
        if (count($taskKeys) > 1) {
            return self::refusal(NameMark::fromStars('*Run Again with Other Options* runs one task, and the chosen files wait for ') . CountFormatter::withNoun(count($taskKeys), 'task', 'tasks') . '. Choose the files of one task.');
        }
        $definition = $this->taskRegistry->get($taskKeys[0]);
        if ($definition === null || !$definition->isTaskPickerEligible()) {
            return self::refusal(NameMark::fromStars('*Run Task* does not start ') . ($definition?->getLabel() ?? 'this task') . ', so its staged files cannot be run again.');
        }
        $busy = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($busy->isFailure()) {
            return $busy;
        }
        foreach ($rows as $row) {
            if (isset($busy->getValue()[$row->id])) {
                return self::refusal(basename($row->sourcePath) . ' is being installed now, so it cannot be run again.');
            }
        }
        $newest = max(array_map(static fn(StagedOutput $row): int => $row->jobId, $rows));
        $jobResult = $this->taskJobRepository->getById($newest)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('The run that staged these files, task run #' . $newest . ', is no longer recorded, so its options are not known.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['rows' => $rows, 'definition' => $definition, 'job' => $jobResult->getValue()]);
    }

    /**
     * The files each row's run worked on: its original and, for a join, each later part the
     * library holds, which the row archives, in the rows' order and once each. A subtitle or
     * another file beside a video that the row archives with it is no part, so only a video or
     * audio file counts.
     *
     * @param list<StagedOutput> $rows
     * @return Result<list<array{type: string, path: string, id?: int}>>
     */
    private function targetsOf(array $rows): Result
    {
        $paths = [];
        $partPaths = [];
        foreach ($rows as $row) {
            $paths[$row->sourcePath] = true;
            foreach ($row->files as $file) {
                if ($file->role === StagedFileRole::Archive && $file->tempPath !== $row->sourcePath
                    && FileTypeService::isPrimaryMediaExtension(FileExtension::of($file->tempPath))) {
                    $partPaths[$file->tempPath] = true;
                }
            }
        }
        $ids = $this->mediaFileRepository->findLiveFileIdsByPaths(array_keys($paths + $partPaths))->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return $ids;
        }
        $ids = $ids->getValue();
        $targets = [];
        foreach (array_keys($paths + $partPaths) as $path) {
            $path = (string) $path;
            if (isset($paths[$path])) {
                $targets[] = isset($ids[$path]) ? ['type' => 'file', 'path' => $path, 'id' => $ids[$path]] : ['type' => 'file', 'path' => $path];
            } elseif (isset($ids[$path])) {
                $targets[] = ['type' => 'file', 'path' => $path, 'id' => $ids[$path]];
            }
        }

        return Result::successWithArray($targets);
    }

    /**
     * The options of the run that staged the rows, as a person's repeat of it carries them. Edit
     * Tracks keeps its recipes out, because the presets the dialog chooses plan the run again.
     *
     * @return array<string, mixed>
     */
    private function optionsOf(TaskJob $job): array
    {
        $options = $this->repeatedOptions->of($job);
        unset($options['track_recipes']);

        return $options;
    }

    /** @param non-empty-list<StagedOutput> $stopped */
    private static function stoppedSentence(array $stopped): string
    {
        return count($stopped) === 1
            ? 'The run that staged ' . basename($stopped[0]->sourcePath) . ' was stopped while it installed, so its original comes back from the trash and its outputs go to the trash before this run starts.'
            : CountFormatter::withNoun(count($stopped), 'run', 'runs') . ' that staged these files were stopped while they installed, so their originals come back from the trash and their outputs go to the trash before this run starts.';
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
