<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues Purge Scanned Data once a person confirms a purge on Settings → Libraries or Settings →
 * Database, Remove Empty Titles and Remove Albums Without Audio or Video included, and answers
 * the job's ID, which the page follows to show the purge's progress where the person started it.
 *
 * The purge waits for a scan or a connection's read that is running, and none starts while it
 * runs, because the task conflicts with them. See {@see PurgeScannedDataSystemTask}.
 */
final class PurgeScannedDataLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Purges the library `$libraryId`, and removes the library whose config key is
     * `$removeLibraryKey` after the purge when it is not empty.
     *
     * @return Result<int> the job's ID
     */
    public function library(int $libraryId, string $libraryName, string $removeLibraryKey = ''): Result
    {
        return $this->launch(
            ['purge_library_id' => $libraryId, ...self::removal(PurgeScannedDataSystemTask::REMOVE_LIBRARY, $removeLibraryKey)],
            $libraryName,
        );
    }

    /**
     * Purges the library path `$path`, and removes it from the library whose config key is
     * `$removeFromLibraryKey` after the purge when it is not empty.
     *
     * @return Result<int> the job's ID
     */
    public function path(string $path, string $removeFromLibraryKey = ''): Result
    {
        return $this->launch(
            ['purge_path' => $path, ...self::removal(PurgeScannedDataSystemTask::REMOVE_PATH, $removeFromLibraryKey)],
            $path,
        );
    }

    /**
     * Purges the work folder at `$path`, and removes the work folder `$workFolderId` after it.
     *
     * @return Result<int> the job's ID
     */
    public function workFolder(string $path, string $workFolderId): Result
    {
        return $this->launch(
            ['purge_path' => $path, ...self::removal(PurgeScannedDataSystemTask::REMOVE_WORK_FOLDER, $workFolderId)],
            $path,
        );
    }

    /**
     * Purges the files no library claims, and the titles with no folder.
     *
     * @return Result<int> the job's ID
     */
    public function orphanedFiles(): Result
    {
        return $this->launch(['purge_orphaned_files' => true], 'Orphaned files');
    }

    /**
     * Purges the titles that hold no file, with the titles among them that hold a person's tags
     * or choices only when the person checked them, as `$checkedTitleIds`.
     *
     * @param list<int> $checkedTitleIds
     * @return Result<int> the job's ID
     */
    public function emptyTitles(array $checkedTitleIds): Result
    {
        return $this->launch(
            ['purge_titles' => PurgeScannedDataSystemTask::PURGE_EMPTY_TITLES, 'purge_title_ids' => self::idList($checkedTitleIds)],
            'Empty titles',
        );
    }

    /**
     * Purges the albums whose files hold no audio or video that the person chose, as
     * `$albumTitleIds`.
     *
     * @param list<int> $albumTitleIds
     * @return Result<int> the job's ID
     */
    public function albumsWithoutMedia(array $albumTitleIds): Result
    {
        return $this->launch(
            ['purge_titles' => PurgeScannedDataSystemTask::PURGE_ALBUMS_WITHOUT_MEDIA, 'purge_title_ids' => self::idList($albumTitleIds)],
            'Albums without audio or video',
        );
    }

    /**
     * The distinct positive IDs, separated by commas, as the task's option holds them.
     *
     * @param list<int> $ids
     */
    private static function idList(array $ids): string
    {
        return implode(',', array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))));
    }

    /**
     * @return array<string, string>
     */
    private static function removal(string $what, string $key): array
    {
        return $key === '' ? [] : ['then_remove' => $what, 'remove_key' => $key];
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<int>
     */
    private function launch(array $options, string $summary): Result
    {
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(PurgeScannedDataSystemTask::class),
            'options'        => $options,
            'target_paths'   => [],
            'target_summary' => $summary,
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return $launched;
        }
        $jobId = Cast::toInt(Cast::toStringKeyedArray($launched->getValue())['job_id'] ?? 0);
        if ($jobId < 1) {
            return Result::runtimeFailure(NameMark::fromStars('*Purge Scanned Data* could not be queued.'), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($jobId, NameMark::fromStars('*Purge Scanned Data* queued.'), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }
}
