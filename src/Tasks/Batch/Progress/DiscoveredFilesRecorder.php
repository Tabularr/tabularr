<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Seeds a task's file table from a freshly discovered path list and publishes the discovery
 * accelerator event. A list that cannot be written is given back as a failure, which stops the
 * run before its first file.
 *
 * Both {@see \App\Tasks\Cli\BatchProgressBridge} and
 * {@see \App\Tasks\Execution\Support\WorkerBatchProgressListener} delegate here, so the resolve,
 * insert and publish behavior cannot drift between the two paths.
 *
 * Stateless and shareable: the caller owns the per-run dedup set and passes it in by
 * reference, so nothing survives between runs inside this service.
 */
class DiscoveredFilesRecorder
{
    public function __construct(
        private readonly TaskJobRepository          $taskJobRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly LoggerInterface            $logger,
        private readonly ResultHandler              $resultHandler,
    ) {}

    /**
     * Resolve fresh paths to media_files ids, list them in the run as queued, and publish the
     * discovery accelerator event.
     *
     * @param string[] $files The paths reported this call.
     * @param array<string, int> $seenPaths The paths listed in the run so far, each with its library
     *        ID or 0, mutated by reference. It leaves out a path reported twice, and a run asks it
     *        for the ID of a file that is gone from its path.
     * @param int $scopeFileCount Regular files found before task input rules.
     * @param int $eligibleFileCount Files accepted by task input rules.
     * @return Result<int> The number of not-yet-seen (fresh) paths recorded this call, or the
     *         failure of a list that could not be written, after which the run lists no more.
     */
    public function record(
        int $taskJobId,
        array $files,
        array &$seenPaths,
        int $scopeFileCount,
        int $eligibleFileCount,
    ): Result {
        if ($taskJobId < 1) {
            return Result::successWithInt(0, 'No run to list the files of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The counts and the announcements are best-effort side work, but the list is not: a
        // run that cannot write it would change files with no record of what it changed, so a
        // failure to write it is given back and the run stops.
        try {
            $eligibleFileCount = max(count($files), $eligibleFileCount);
            $scopeFileCount = max($eligibleFileCount, $scopeFileCount);
            $this->taskJobLifecycleRepository->updateDiscoveryCounts(
                $taskJobId,
                $scopeFileCount,
                $eligibleFileCount,
            )->log($this->resultHandler, __METHOD__);

            if ($files === []) {
                return Result::successWithInt(0, 'No files to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            // Resolved and inserted in chunks rather than as one whole-run map. Holding
            // every discovered path's media_files row at once measured about 114 MB on a
            // 138,000-file library, the largest allocation in a batch run, and it sat
            // alongside the caller's $files for the rest of the run. Chunking bounds it to
            // TASK_DISCOVERY_SEED_CHUNK_PATHS rows at a time and changes nothing about what
            // ends up in the run's file list.
            //
            // A chunk is also a better query than the whole set: $files arrives sorted from
            // FileSearch::searchFromPaths, so a contiguous chunk has a narrow common prefix
            // and getMediaFileRowsByPaths' range scan stays precise instead of spanning the
            // library.
            $freshCount = 0;
            $resolvedCount = 0;
            $unresolvedCount = 0;
            $chunk = [];

            foreach ($files as $path) {
                $normalized = Cast::toString($path);
                if (PathNormalizer::isBlank($normalized) || isset($seenPaths[$normalized])) {
                    continue;
                }
                $seenPaths[$normalized] = 0;
                $chunk[] = $normalized;
                $freshCount++;

                if (count($chunk) >= SettingsRegistry::TASK_DISCOVERY_SEED_CHUNK_PATHS) {
                    $seeded = $this->seedChunk($taskJobId, $chunk, $seenPaths);
                    if ($seeded->isFailure()) {
                        return $seeded;
                    }
                    [$resolved, $unresolved] = $seeded->getValue();
                    $resolvedCount += $resolved;
                    $unresolvedCount += $unresolved;
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $seeded = $this->seedChunk($taskJobId, $chunk, $seenPaths);
                if ($seeded->isFailure()) {
                    return $seeded;
                }
                [$resolved, $unresolved] = $seeded->getValue();
                $resolvedCount += $resolved;
                $unresolvedCount += $unresolved;
                $chunk = [];
            }

            if ($freshCount === 0) {
                return Result::successWithInt(0, 'Every file was listed already.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            $this->logger->debug(sprintf(
                'job=%d fresh=%s resolved=%s unresolved=%s.',
                $taskJobId,
                CountFormatter::format($freshCount),
                CountFormatter::format($resolvedCount),
                CountFormatter::format($unresolvedCount),
            ), LogCategory::forClass(self::class));

            return Result::successWithInt($freshCount, 'Files listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        } catch (\Throwable $e) {
            return Result::databaseFailure('Could not list the run\'s files: ' . $e->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
    }

    /**
     * Lists the files a run's working table holds after place `$afterSeq` up to place `$lastSeq`,
     * for a run that writes its list a few thousand files at a time, in the run's order, each in
     * the season or title row the table names, after it found each file's library ID in the
     * table. The rows are written in SQL from the table, and no file passes through PHP. A reader
     * is told of the list once it is whole, by {@see announceListed()}.
     *
     * @return Result<int> How many files were added, or the failure of a list that could not be written.
     */
    public function recordFromWorkingTable(int $taskJobId, ListedFilesTable $table, int $afterSeq, int $lastSeq): Result
    {
        if ($taskJobId < 1 || $lastSeq <= $afterSeq) {
            return Result::successWithInt(0, 'No files to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $found = $table->resolveIds($afterSeq, $lastSeq);
        if ($found->isFailure()) {
            return Result::databaseFailure('Could not list the run\'s files: ' . $found->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return $this->taskJobLifecycleRepository->seedJobFilesFromWorkingTable($taskJobId, $afterSeq, $lastSeq)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells an open Task Monitor that a run that wrote its list a few thousand files at a time
     * has its list whole, with the discovery accelerator of the first files of the list, which
     * makes the monitor read the list once, now that it shows it.
     */
    public function announceListed(int $taskJobId): void
    {
        if ($taskJobId < 1) {
            return;
        }
        $ids = $this->taskJobRepository->firstListedFileIds($taskJobId, SettingsRegistry::TASK_LISTED_ANNOUNCE_IDS)->log($this->resultHandler, __METHOD__);
        if ($ids->isSuccess() && $ids->getValue() !== []) {
            $this->mercurePublisher->publishFilesDiscovered($taskJobId, $ids->getValue())
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Writes a run's counts once its list is whole: the files in its scope, and those its input
     * rules took, never fewer than `$listed`.
     */
    public function countDiscovered(int $taskJobId, int $scopeFileCount, int $eligibleFileCount): void
    {
        if ($taskJobId < 1) {
            return;
        }
        $this->taskJobLifecycleRepository->updateDiscoveryCounts($taskJobId, $scopeFileCount, $eligibleFileCount)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Resolve one chunk of fresh paths to media_files ids, list them in the run, and publish
     * the discovery accelerator for it.
     *
     * The accelerator publishes per chunk rather than once for the whole run. The listener
     * treats files_discovered as additive, and one message carrying every id of a
     * whole-library run is a multi-megabyte payload the hub must move before the monitor
     * shows anything.
     *
     * @param list<string> $chunk
     * @param array<string, int> $seenPaths As in {@see record()}.
     * @param list<int> $unitIds The season or title row of each path of `$chunk`, in its order, or none.
     * @return Result<array{0: int, 1: int}> [resolved count, unresolved count], or the failure to list the chunk
     */
    private function seedChunk(int $taskJobId, array $chunk, array &$seenPaths, array $unitIds = []): Result
    {
        $fetchResult = $this->taskJobRepository->getMediaFileRowsByPaths($chunk);
        $mediaRowsByPath = $fetchResult->isSuccess() ? $fetchResult->getValue() : [];

        // The list numbers files in the order they are seeded, which is the monitor's order,
        // so a chunk is seeded in path order with each path resolved or not.
        $files = [];
        $resolvedIds = [];
        $unresolvedCount = 0;
        foreach ($chunk as $index => $freshPath) {
            $mediaRow = $mediaRowsByPath[$freshPath] ?? null;
            $mediaFileId = 0;
            if ($mediaRow !== null && isset($mediaRow['id'])) {
                $mediaFileId = Cast::toInt($mediaRow['id']);
                $resolvedIds[] = $mediaFileId;
                $seenPaths[$freshPath] = $mediaFileId;
            } else {
                $unresolvedCount++;
            }
            $files[] = $unitIds === []
                ? ['mediaFileId' => $mediaFileId, 'path' => $freshPath]
                : ['mediaFileId' => $mediaFileId, 'path' => $freshPath, 'unitId' => $unitIds[$index] ?? 0];
        }

        $listed = $this->taskJobLifecycleRepository->seedJobFiles($taskJobId, $files)
            ->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }

        // Publish the discovery accelerator for the resolved ids only. An unresolved path
        // has no integer key and appears on the next authoritative pull.
        if ($resolvedIds !== []) {
            $this->mercurePublisher->publishFilesDiscovered($taskJobId, $resolvedIds)
                ->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray([count($resolvedIds), $unresolvedCount], 'Chunk listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
