<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Re-resolves a task target whose file no longer exists on disk to the current live file
 * for the same durable identity. It uses database identity alone and never a name or
 * similarity guess.
 *
 * Sonarr and Radarr fire several queued task launches for the same import path, and the
 * jobs queue serially per path. After the first task renames the file, through the `[CMv1]`
 * custom-format tag or an extension change such as convert-to-mp4, the later tasks target a
 * path that no longer exists. Rather than die on "file not found", those runs re-resolve to
 * the renamed file, which is what the app should do on its own.
 *
 * It runs in {@see \App\Tasks\Execution\BatchTaskAdapter} right before
 * {@see TaskTargetExpander}, the placement where every trigger converges, and it runs for
 * every trigger. It is read-only, so it applies equally to a dry run.
 *
 * The resolution rules are strict and applied in order. Each carries its own pitfall note
 * at the site.
 *
 * Rule 1 is an exact stored-path lookup in `media_files`, in any state, soft-deleted rows
 * included. No row means it gives up, because the database has never seen this path and
 * there is no identity to follow.
 *
 * Rule 2 follows `media_file_events` hops from `media_file_id` to `new_media_file_id`, the
 * authoritative per-file replacement log, with a visited-set loop guard and a hop cap. A
 * live end row whose path exists on disk resolves.
 *
 * Rule 3 falls back to the row's `media_item_id` and the live `media_files` rows for the
 * same item. Exactly one on-disk candidate resolves. Zero candidates or more than one
 * gives up, because ambiguity is never guessed.
 */
final class StaleTargetResolver
{
    private const int MAX_CHAIN_HOPS = 10;

    public function __construct(
        private readonly MediaFileRepository      $mediaFileRepository,
        private readonly MediaFileEventRepository $mediaFileEventRepository,
        private readonly TaskQueueRepository      $taskQueueRepository,
        private readonly LoggerInterface          $logger,
        private readonly ResultHandler            $resultHandler,
    ) {}

    /**
     * Substitute any missing file target with its current live path where durable identity
     * allows. Every other target passes through unchanged, covering existing files,
     * directories and unresolvable misses, which preserves the original requested path in
     * the job's file list for the audit trail.
     *
     * @param string[] $targetPaths
     * @return string[]
     */
    public function resolve(array $targetPaths, string $taskKey, int $jobId): array
    {
        $resolved = [];
        foreach ($targetPaths as $path) {
            $resolved[] = $this->resolveOne($path, $taskKey, $jobId);
        }
        return $resolved;
    }

    private function resolveOne(string $path, string $taskKey, int $jobId): string
    {
        // FileSearch walks a directory live, so a directory is never re-resolved. An
        // existing path is always taken at face value. Re-resolution triggers only when the
        // target is missing, so the resolver never "improves" a live target that a
        // different file may have been re-created under.
        if ($path === '' || is_dir(WindowsLongPath::forPhp($path)) || file_exists(WindowsLongPath::forPhp($path))) {
            return $path;
        }

        // Rule 1 is an exact stored-path lookup, using the same comparison the scanner
        // writes with rather than a bespoke normalization. No row means no identity to
        // follow. A read the database did not answer is logged, and the target keeps the path
        // it was given, as a replacement read that fails does below.
        $identityRead = $this->mediaFileRepository->findMediaFileIdentityByPath($path)->log($this->resultHandler, __METHOD__);
        if ($identityRead->isFailure()) {
            return $path;
        }
        $identity = $identityRead->getValue();
        if ($identity === null) {
            $this->logger->info('give up: no media_files row for missing target ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
            return $path;
        }

        $startId = $identity['id'];
        $mediaItemId = $identity['media_item_id'];

        // Rule 2 is the per-file event chain. It is preferred because it is unambiguous
        // rather than per-item. When the database does not answer about the file at the
        // chain's end, the target keeps its path, because the per-item fallback could then pick
        // another file than the one the chain names.
        $chainRead = $this->resolveByEventChain($startId, $path)->log($this->resultHandler, __METHOD__);
        if ($chainRead->isFailure()) {
            return $path;
        }
        $chainPath = $chainRead->getValue();
        if ($chainPath !== null) {
            return $this->accept($path, $chainPath, $mediaItemId, 'event-chain', $taskKey, $jobId);
        }

        // Rule 3 is the per-item fallback, taking exactly one live on-disk file for the
        // item.
        $itemPath = $this->resolveByMediaItem($mediaItemId);
        if ($itemPath !== null) {
            return $this->accept($path, $itemPath, $mediaItemId, 'media-item', $taskKey, $jobId);
        }

        $this->logger->info(sprintf(
            'give up: no unambiguous live file for %s (media_item_id=%d).',
            LogText::path($path),
            $mediaItemId,
        ), LogCategory::forClass(self::class));
        return $path;
    }

    /**
     * Walk `media_file_events` forward from $startId. Rule 2's live and on-disk requirement
     * is what makes an unrecorded or failed rename, such as a stranded output, fail to
     * resolve instead of inventing a path the database cannot corroborate. A read of the
     * chain's last file that the database did not answer is a failure.
     *
     * @return Result<string|null>
     */
    private function resolveByEventChain(int $startId, string $originalPath): Result
    {
        $visited = [$startId => true];
        $current = $startId;
        $hops = 0;

        while (true) {
            // A replacement the database did not answer about is a failure, so the target keeps
            // the path it was given rather than resolve to a file part of the way along the chain.
            $replacement = $this->mediaFileEventRepository->findForwardReplacement($current);
            if ($replacement->isFailure()) {
                return $replacement;
            }
            $next = $replacement->getValue();
            if ($next === null) {
                break;
            }
            if (isset($visited[$next])) {
                $this->logger->warning(sprintf(
                    'event-chain loop at file ID %d for %s; giving up chain.',
                    $next,
                    LogText::path($originalPath),
                ), LogCategory::forClass(self::class));
                return Result::success();
            }
            if (++$hops > self::MAX_CHAIN_HOPS) {
                $this->logger->warning(sprintf(
                    'event-chain exceeded %s hops for %s; giving up chain.',
                    CountFormatter::format(self::MAX_CHAIN_HOPS),
                    LogText::path($originalPath),
                ), LogCategory::forClass(self::class));
                return Result::success();
            }
            $visited[$next] = true;
            $current = $next;
        }

        if ($current === $startId) {
            return Result::success(); // Nothing replaced the file.
        }

        $endRead = $this->mediaFileRepository->findMediaFileById($current);
        if ($endRead->isFailure()) {
            return $endRead;
        }
        $endRow = $endRead->getValue();
        if ($endRow === null) {
            return Result::success();
        }

        $endPath = $endRow['file_path'];
        if ($endRow['deleted_at'] !== null || $endPath === '' || !file_exists(WindowsLongPath::forPhp($endPath))) {
            return Result::success();
        }

        return Result::successWithString($endPath);
    }

    /**
     * Per-item fallback. It requires exactly one live on-disk candidate. A kept duplicate
     * quality or a versioned copy makes the item ambiguous, and ambiguity is a give-up
     * rather than a guess.
     */
    private function resolveByMediaItem(int $mediaItemId): ?string
    {
        if ($mediaItemId < 1) {
            return null;
        }

        $onDisk = [];
        foreach ($this->mediaFileRepository->findLiveFilesByMediaItemId($mediaItemId) as $liveRow) {
            $candidate = $liveRow['file_path'];
            if ($candidate !== '' && file_exists(WindowsLongPath::forPhp($candidate)) && !in_array($candidate, $onDisk, true)) {
                $onDisk[] = $candidate; // dedupe by path
            }
        }

        if (count($onDisk) !== 1) {
            return null;
        }

        return $onDisk[0];
    }

    /**
     * Log an accepted substitution and honor the per-path queue exclusivity that was keyed
     * on the old path. When another running job for this task now holds the resolved path,
     * this run must not proceed against it concurrently. It keeps the original missing
     * target so the run skips it, rather than letting two jobs mutate the same new file at
     * once. That is conservative by design, and there is no mid-run requeue.
     */
    private function accept(string $oldPath, string $newPath, int $mediaItemId, string $rule, string $taskKey, int $jobId): string
    {
        $conflict = $this->taskQueueRepository->hasActiveJobForPath($newPath, [$taskKey], [$jobId], true, onDisk: true)
            ->log($this->resultHandler, __METHOD__);
        if ($conflict->isFailure()) {
            $this->logger->warning(sprintf(
                'Queue lookup failed for %s. The original target %s is kept.',
                LogText::path($newPath),
                LogText::path($oldPath),
            ), LogCategory::forClass(self::class));
            return $oldPath;
        }
        if ($conflict->getValue() === true) {
            $this->logger->info('Another running task holds the replacement file, so the original target is kept for skipping.', LogCategory::forClass(self::class));
            $this->logger->debug(sprintf(
                'Replacement held: %s to %s (%s).',
                LogText::path($oldPath),
                LogText::path($newPath),
                $rule,
            ), LogCategory::forClass(self::class));
            return $oldPath;
        }

        $this->logger->verbose('Resolved the moved or renamed target ' . LogText::path($oldPath) . ' to ' . LogText::path($newPath) . '.', LogCategory::forClass(self::class));
        return $newPath;
    }
}
