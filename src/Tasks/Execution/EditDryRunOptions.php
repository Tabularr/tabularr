<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskRunScope;
use App\Tasks\User\Convert\EditTracks;

/**
 * Edit Options, which a dry run's Task Monitor offers: the Run Task dialog opens on the dry run's
 * task with its options, files and scope, a person changes an option, and a new dry run starts.
 *
 * {@see form()} answers what the dialog opens with, and {@see launch()} starts the new run
 * through {@see TaskLifecycleService::runWithEditedOptions()}. Both read the dry run's files and
 * folders the same way, so the run takes exactly what the dialog's target line counted: each
 * file the library still holds that is on the disk, each folder that still exists, and each file
 * outside the library that is still on the disk. The rest no longer exist, and the dialog says
 * how many.
 *
 * Edit Tracks' job keeps its presets' recipes and not the presets, so the dialog chooses each
 * preset whose recipe is the one the dry run used, in the dry run's order, and says how many
 * recipes match no preset any more, because their preset was changed or deleted since.
 */
final class EditDryRunOptions
{
    public function __construct(
        private readonly TaskJobRepository $taskJobRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskLifecycleService $taskLifecycleService,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether a run's Task Monitor offers Edit Options: a dry run of a task the Run Task dialog
     * starts, while it waits, works, or has ended, but not while it is being stopped, because a
     * person who stops a dry run has already chosen what happens to it.
     */
    public static function isOffered(TaskJob $job, bool $dialogStartsTask): bool
    {
        $stopping = JobLifecycle::isUnfinishedStatus($job->status)
            && ($job->status === JobLifecycle::CancelRequested->value || $job->cancelRequestedAt !== null);

        return $dialogStartsTask && $job->isDryRun() && !$stopping;
    }

    /**
     * What the Run Task dialog opens with for dry run `$jobId`: its task, the options of
     * {@see TaskLifecycleService::editableOptions()}, the files and folders that still exist as
     * `targets`, the scope line of a run that named none, the table view a view's task read,
     * Edit Tracks' presets, and the lines the dialog shows above the options.
     *
     * @return Result<array{job_id: int, task_key: string, options: array<string, mixed>, targets: list<array{type: string, path: string, id?: int}>, scope: string, view_summary: string, preset_ids: list<string>, notices: list<array{message: string, type: string}>}>
     */
    public function form(int $jobId): Result
    {
        $edited = $this->editedRun($jobId);
        if ($edited->isFailure()) {
            return $edited;
        }
        [$job, $definition] = $edited->getValue();
        $targets = $this->targetsOf($job)->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return $targets;
        }
        ['targets' => $present, 'gone_files' => $goneFiles, 'gone_folders' => $goneFolders] = $targets->getValue();

        $notices = [];
        if ($job->targetPaths !== [] && $present === []) {
            $notices[] = ['message' => self::nothingLeft(), 'type' => 'warning'];
        } elseif ($goneFiles + $goneFolders > 0) {
            $notices[] = ['message' => self::goneSentence($goneFiles, $goneFolders), 'type' => 'warning'];
        }

        $presetIds = [];
        if ($definition->getClassName() === EditTracks::class) {
            $presets = $this->presetsOf($job)->log($this->resultHandler, __METHOD__);
            if ($presets->isFailure()) {
                return $presets;
            }
            ['ids' => $presetIds, 'unmatched' => $unmatched] = $presets->getValue();
            if ($unmatched > 0) {
                $notices[] = ['message' => $unmatched === 1
                    ? 'A preset the dry run used was changed or deleted since, so it is not chosen.'
                    : CountFormatter::withNoun($unmatched, 'preset', 'presets') . ' the dry run used were changed or deleted since, so they are not chosen.', 'type' => 'warning'];
            }
        }

        if (JobLifecycle::isUnfinishedStatus($job->status)) {
            $notices[] = ['message' => 'Dry run #' . $job->id . ' has not finished, so it stops when this run starts.', 'type' => 'info'];
        }

        $options = $this->taskLifecycleService->editableOptions($job);

        return Result::successWithArray([
            'job_id' => $job->id,
            'task_key' => $job->taskKey,
            'options' => $options,
            'targets' => $present,
            'scope' => self::scopeOf($job, $definition),
            'view_summary' => $definition->targetsTableView() && is_string($options['view_summary'] ?? null) ? $options['view_summary'] : '',
            'preset_ids' => array_map(strval(...), $presetIds),
            'notices' => $notices,
        ], 'Read the options of dry run #' . $job->id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Starts the run Edit Options launches from dry run `$jobId`, over the dry run's files and
     * folders that still exist, with the dialog's `$options` and, for Edit Tracks, `$presetIds`.
     *
     * @param array<string, mixed> $options
     * @param list<int> $presetIds
     * @return Result<mixed>
     */
    public function launch(int $jobId, array $options, array $presetIds, bool $firstScanAcknowledged): Result
    {
        $edited = $this->editedRun($jobId);
        if ($edited->isFailure()) {
            return $edited;
        }
        [$job] = $edited->getValue();
        $targets = $this->targetsOf($job)->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return $targets;
        }
        $paths = array_map(static fn(array $target): string => $target['path'], $targets->getValue()['targets']);
        if ($job->targetPaths !== [] && $paths === []) {
            return Result::invalidArgumentFailure(self::nothingLeft(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->taskLifecycleService->runWithEditedOptions($job, $paths, $options, $presetIds, $firstScanAcknowledged);
    }

    /**
     * The dry run and its task, or the refusal of a run Edit Options does not open.
     *
     * @return Result<array{0: TaskJob, 1: TaskDefinition}>
     */
    private function editedRun(int $jobId): Result
    {
        if ($jobId < 1) {
            return Result::invalidArgumentFailure('Invalid task run ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $job = $jobResult->getValue();
        $definition = $this->taskRegistry->get($job->taskKey);
        if ($definition === null || !self::isOffered($job, $definition->isTaskPickerEligible())) {
            return Result::invalidArgumentFailure('Edit Options opens a dry run of a task that Run Task starts, unless the dry run is being stopped.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([$job, $definition]);
    }

    /**
     * The dry run's targets that still exist, in its order, each a file or a folder, with a
     * library file's id, and how many files and folders no longer exist. A file the library holds
     * is there while its row is live and the file is on the disk, so a file a scan found gone, or
     * one deleted since that no scan has seen yet, counts as gone. A path the library holds no
     * live file at is a folder while the folder exists, and a file outside the library while that
     * file does. A gone path the library recorded as a file counts as a file, and any other as a
     * folder.
     *
     * @return Result<array{targets: list<array{type: string, path: string, id?: int}>, gone_files: int, gone_folders: int}>
     */
    private function targetsOf(TaskJob $job): Result
    {
        $ids = $this->mediaFileRepository->findLiveFileIdsByPaths($job->targetPaths)->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return $ids;
        }
        $ids = $ids->getValue();
        $targets = [];
        $gone = [];
        foreach ($job->targetPaths as $path) {
            if (isset($ids[$path])) {
                if (is_file($path)) {
                    $targets[] = ['type' => 'file', 'path' => $path, 'id' => $ids[$path]];
                } else {
                    $gone[] = $path;
                }
            } elseif (is_dir($path)) {
                $targets[] = ['type' => 'folder', 'path' => $path];
            } elseif (is_file($path)) {
                $targets[] = ['type' => 'file', 'path' => $path];
            } else {
                $gone[] = $path;
            }
        }
        $goneFiles = 0;
        if ($gone !== []) {
            $recorded = $this->mediaFileRepository->findRecordedFilePaths($gone)->log($this->resultHandler, __METHOD__);
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $goneFiles = count($recorded->getValue());
        }

        return Result::successWithArray(['targets' => $targets, 'gone_files' => $goneFiles, 'gone_folders' => count($gone) - $goneFiles]);
    }

    /**
     * The ids of the Edit Tracks presets whose recipe is one the dry run used, in the dry run's
     * order, and how many of its recipes match no preset.
     *
     * @return Result<array{ids: list<int>, unmatched: int}>
     */
    private function presetsOf(TaskJob $job): Result
    {
        $recipes = $job->taskOptions()['track_recipes'] ?? [];
        $recipes = is_array($recipes) ? array_values(array_filter($recipes, is_array(...))) : [];
        if ($recipes === []) {
            return Result::successWithArray(['ids' => [], 'unmatched' => 0]);
        }
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $presets;
        }
        $byRecipe = [];
        foreach ($presets->getValue() as $preset) {
            $recipe = $preset->options['track_recipe'] ?? null;
            if ($preset->taskKey === $job->taskKey && is_array($recipe)) {
                $byRecipe[self::recipeKey($recipe)] ??= $preset->id;
            }
        }
        $ids = [];
        $unmatched = 0;
        foreach ($recipes as $recipe) {
            $id = $byRecipe[self::recipeKey($recipe)] ?? null;
            if ($id === null) {
                $unmatched++;
            } elseif (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return Result::successWithArray(['ids' => $ids, 'unmatched' => $unmatched]);
    }

    /**
     * A recipe as one text that two equal recipes share whatever order their keys were saved in.
     *
     * @param array<mixed> $recipe
     */
    private static function recipeKey(array $recipe): string
    {
        return serialize(self::sortedKeys($recipe));
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function sortedKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $item): mixed => is_array($item) ? self::sortedKeys($item) : $item, $value);
    }

    /**
     * The scope line of a dry run that named no file or folder, as the run recorded it, or empty
     * for a run that named some, and for a task whose target is the table's view or a fixed one
     * of its own, which the dialog names itself.
     */
    private static function scopeOf(TaskJob $job, TaskDefinition $definition): string
    {
        if ($job->targetPaths !== [] || $definition->targetsTableView() || $definition->fixedTarget() !== '') {
            return '';
        }

        return $job->targetSummary !== null && $job->targetSummary !== '' ? $job->targetSummary : TaskRunScope::EVERY_LIBRARY;
    }

    /** Says how many of the dry run's files and folders no longer exist. */
    private static function goneSentence(int $files, int $folders): string
    {
        $parts = array_filter([
            $files > 0 ? CountFormatter::withNoun($files, 'file', 'files') : '',
            $folders > 0 ? CountFormatter::withNoun($folders, 'folder', 'folders') : '',
        ], static fn(string $part): bool => $part !== '');

        return implode(' and ', $parts) . ' of the dry run no longer ' . ($files + $folders === 1 ? 'exists' : 'exist') . ', so this run leaves ' . ($files + $folders === 1 ? 'it' : 'them') . ' out.';
    }

    private static function nothingLeft(): string
    {
        return 'None of the files and folders of the dry run exists any more, so there is nothing to run on.';
    }
}
