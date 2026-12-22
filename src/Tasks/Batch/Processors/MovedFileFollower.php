<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\WritePolicy;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\FileFilter;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Models\FollowedFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Support\MovedTargetState;
use App\Tasks\Execution\Support\StaleTargetResolver;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Plans\TaskPlanRegistry;

/**
 * Finds a file of a run that moved before the run reached it, and decides whether the run still
 * works on it there.
 *
 * A run lists its files when it starts, and another run, Sonarr, or Radarr can rename a file or its
 * title folder meanwhile. {@see StaleTargetResolver} says where the file is now, by its ID in the
 * library. The run works on it there only when it is still a file the run was given: inside the
 * run's folders, in a library it may change, of a kind the task takes, and not one the run works
 * on already. Any other is left out with a report that says where it went. Nothing here is asked
 * about a file that is at its path, so a run in which nothing moved costs nothing more.
 *
 * Built per run by {@see BatchItemProcessorFactory}. See docs/TASK_ENGINE.md "A file that moves
 * before the run reaches it".
 */
class MovedFileFollower
{
    /** The run's file rules, built when the first file moved. */
    private ?FileFilter $filter = null;

    public function __construct(
        private readonly StaleTargetResolver        $staleTargetResolver,
        private readonly RunOptions                 $runOptions,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly WritePolicy                $writePolicy,
        private readonly TaskRunHistory             $taskRunHistory,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly TaskPlanRegistry           $taskPlanRegistry,
        private readonly ResultHandler              $resultHandler,
        private readonly object                     $processor,
        private readonly ?Task                      $task,
        private readonly int                        $jobId,
    ) {}

    /**
     * Where the file that is gone from `$path` is now, or null when the library does not say, so
     * the file reads as gone.
     *
     * @param int $mediaFileId The library ID the run lists the file by, or 0 when it has none.
     */
    public function follow(string $path, int $mediaFileId): ?FollowedFile
    {
        // A task that names where its files are, as a restore from the trash does, opts out of this too.
        if ($this->task !== null && !$this->task->resolvesStaleTargets) {
            return null;
        }
        $target = $this->staleTargetResolver->follow($path, $mediaFileId, $this->taskRunHistory->currentTaskKey(), $this->jobId, $this->task->removesFiles ?? false);
        $reason = match ($target->state) {
            MovedTargetState::Unknown           => null,
            MovedTargetState::InTrash           => FileReport::REASON_IN_TRASH,
            MovedTargetState::Replaced          => FileReport::REASON_REPLACED,
            MovedTargetState::HeldByAnotherRun  => FileReport::REASON_OTHER_RUN_HAS_IT,
            MovedTargetState::Found             => $this->reasonToLeave($path, $target->path) ?? '',
        };
        if ($reason === null) {
            return null;
        }
        if ($reason === '') {
            $followed = $this->taskJobLifecycleRepository->followJobFile($this->jobId, $mediaFileId, $path, $target->mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($followed->isFailure()) {
                return null;
            }
            $reason = $followed->getValue() ? '' : FileReport::REASON_LISTED_ALREADY;
        }
        if ($reason !== '') {
            $report = FileReport::summary($reason);

            return FollowedFile::leftOut($path, $target->path === '' ? $report : $report->withDetail(self::whereItIs($target->path)));
        }
        $this->taskPlanRegistry->follow($path, $target->path);

        return FollowedFile::at($path, $target->path, $target->mediaFileId);
    }

    /** The sentence of a left out file's report that says where it went. */
    public static function whereItIs(string $path): FileReportDetail
    {
        return FileReportDetail::text('The file is now at ' . $path . '.');
    }

    /** Why a file that is at `$path` now is none of the run's files any more, or null when it still is one. */
    private function reasonToLeave(string $from, string $path): ?string
    {
        if ($this->titlePathResolver->getTitlePath($path) === '' && !($this->task->acceptsOutsideLibraryPaths ?? false)) {
            return FileReport::REASON_LEFT_LIBRARIES;
        }
        if (!$this->isInTheRunsFolders($from, $path)) {
            return FileReport::REASON_LEFT_FOLDERS;
        }
        $writes = $this->task === null || $this->task->writesFiles;
        if ($writes && !$this->runOptions->isDryRun() && $this->writePolicy->placementVerdictFor($path)->isRefused()) {
            return FileReport::REASON_NOW_READ_ONLY;
        }
        if ($this->processor instanceof ProvidesOwnFilesInterface) {
            return null;
        }
        $this->filter ??= FileFilter::fromRunOptions($this->runOptions, $this->exclusionPolicyFactory->current(), null, $this->libraryRegistry->getLibrariesAndWorkFolders());
        if ($this->filter->accepts($path)) {
            return null;
        }

        return strtolower(FileExtension::of($from)) === strtolower(FileExtension::of($path))
            ? FileReport::REASON_NOW_FILTERED
            : FileReport::REASON_OTHER_KIND;
    }

    /**
     * Whether a file that moved is still in what the run was given. A run over every library takes
     * it anywhere in one, and a run that was given the file by name takes it wherever it went. A run on a
     * folder takes it inside that folder, or inside the folder's new name when the folder itself was
     * renamed where it is, as a title folder is while a run works on it.
     */
    private function isInTheRunsFolders(string $from, string $path): bool
    {
        $folders = $this->runOptions->getDirectories();
        if ($folders === []) {
            return true;
        }
        if (array_any($this->runOptions->getFiles(), static fn(mixed $file): bool => PathNormalizer::equalsOnDisk((string) $file, $from))) {
            return true;
        }
        $path = PathNormalizer::normalize($path);
        $from = PathNormalizer::normalize($from);
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize((string) $folder);
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                return true;
            }
            if (!PathNormalizer::isAncestorOrEqualOnDisk($folder, $from) || is_dir(WindowsLongPath::forPhp($folder))) {
                continue;
            }
            $below = substr($from, strlen($folder));
            $renamed = str_ends_with($path, $below) ? substr($path, 0, strlen($path) - strlen($below)) : '';
            if ($renamed !== '' && PathNormalizer::equalsOnDisk(dirname($renamed), dirname($folder))) {
                return true;
            }
        }

        return false;
    }
}
