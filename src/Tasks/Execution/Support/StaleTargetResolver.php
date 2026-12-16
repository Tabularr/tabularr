<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\TitleHistory\TitleHistoryRepository;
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
 * every trigger. A run that finds a file of its own list gone asks it again through
 * {@see follow()}, because the file can move while the run works. It is read-only, so it
 * applies equally to a dry run.
 *
 * The resolution rules are strict and applied in order. Each carries its own pitfall note
 * at the site.
 *
 * Rule 1 finds the file's row: by the library ID when the caller knows it, and else by an exact
 * stored-path lookup in `media_files`, in any state, soft-deleted rows included. A row that is
 * live at another path moved in place, as the rename of a title folder moves every row below
 * it. No row at the path means the folder above it may have moved that way, which the Title
 * History knows by the title's ID. Otherwise it gives up, because the database has never seen
 * this path and there is no identity to follow.
 *
 * Rule 2 follows `media_file_events` hops from `media_file_id` to `new_media_file_id`, the
 * authoritative per-file replacement log, with a visited-set loop guard and a hop cap. A
 * live end row whose path exists on disk resolves.
 *
 * Rule 3 falls back to the row's `media_item_id` and the live `media_files` rows for the
 * same item. Exactly one on-disk candidate resolves, or exactly one with the same content. Zero
 * candidates or more than one gives up, because ambiguity is never guessed. A single candidate
 * of other content must be a file of the same kind, because a video and its subtitles share one
 * item, and must have come when the file left, because an item can hold two versions side by side.
 *
 * A file that went to the trash has no successor by rule 3, because the other files of its item
 * were there before.
 */
final class StaleTargetResolver
{
    private const int MAX_CHAIN_HOPS = 10;

    /**
     * How long before a file left the file that replaced it can have been found, in seconds. A
     * media manager places an upgrade before it removes the old file, and a scan can read the
     * two hours apart.
     */
    private const int REPLACED_WITHIN_SECONDS = 86400;

    private const array TRASH_REASONS = [DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED];

    /**
     * The reasons a row can leave with that end its file, so no other file of its item is it: it
     * was cut into several files, or joined into another file of the run.
     */
    private const array ENDED_REASONS = [DeleteReason::CONSUMED, DeleteReason::JOINED];

    /** @var array<string, ?array{old: string, new: string}> The renamed title folder above each folder asked about. */
    private array $renamedFolders = [];

    public function __construct(
        private readonly MediaFileRepository      $mediaFileRepository,
        private readonly MediaFileEventRepository $mediaFileEventRepository,
        private readonly TaskQueueRepository      $taskQueueRepository,
        private readonly TitleHistoryRepository   $titleHistoryRepository,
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
     * @param bool $removesFiles Whether the task takes its files out of the library, so a file
     *        that replaced a target is never taken for it.
     * @return string[]
     */
    public function resolve(array $targetPaths, string $taskKey, int $jobId, bool $removesFiles = false): array
    {
        // The title folders can have been renamed again since the last run of this worker asked.
        $this->renamedFolders = [];
        $resolved = [];
        foreach ($targetPaths as $path) {
            // FileSearch walks a directory live, so a directory is never re-resolved. An
            // existing path is always taken at face value. Re-resolution triggers only when the
            // target is missing, so the resolver never "improves" a live target that a
            // different file may have been re-created under.
            if ($path === '' || file_exists(WindowsLongPath::forPhp($path))) {
                $resolved[] = $path;
                continue;
            }
            $target = $this->locate($path, 0, $removesFiles, false);
            if ($target->state !== MovedTargetState::Found) {
                $this->logger->info('give up: no file the library knows took the place of the missing target ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
            }
            $resolved[] = $this->accepted($path, $target, $taskKey, $jobId)->state === MovedTargetState::Found ? $target->path : $path;
        }

        return $resolved;
    }

    /**
     * Where a file of a run's own list is now, when it is gone from `$path` by the time the run
     * reaches it. The caller has found it gone.
     *
     * Only what the library recorded counts. A row that still says the file is at `$path` is a
     * file that was deleted, or moved by something Tabularr has not heard from yet, and nothing is
     * guessed for it.
     *
     * @param int $mediaFileId The library ID the run listed the file by, or 0 for a file it listed by its path.
     * @param bool $removesFiles As in {@see resolve()}.
     */
    public function follow(string $path, int $mediaFileId, string $taskKey, int $jobId, bool $removesFiles): MovedTarget
    {
        return $this->accepted($path, $this->locate($path, $mediaFileId, $removesFiles, true), $taskKey, $jobId);
    }

    /**
     * Applies the three rules to a file that is not at `$path`.
     *
     * @param bool $isInRun Whether a run asks about a file of its own list, rather than a launch
     *        about a target, whose row a scan may not have marked gone yet.
     */
    private function locate(string $path, int $mediaFileId, bool $removesFiles, bool $isInRun): MovedTarget
    {
        // Rule 1. A path lookup uses the same comparison the scanner writes with rather than a
        // bespoke normalization. A read the database did not answer is logged, and the file
        // keeps the path it was given, as a replacement read that fails does below.
        $read = ($mediaFileId > 0 ? $this->mediaFileRepository->findMediaFileById($mediaFileId) : $this->mediaFileRepository->findMediaFileIdentityByPath($path))
            ->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return MovedTarget::unknown();
        }
        $row = $read->getValue();
        if ($row === null) {
            return $isInRun ? MovedTarget::unknown() : $this->underARenamedTitleFolder($path);
        }
        $deletedAt = $row['deleted_at'] ?? null;
        $storedPath = $row['file_path'] ?? $path;
        if ($mediaFileId > 0 && $deletedAt === null) {
            if ($storedPath !== '' && $storedPath !== $path && self::isOnDisk($storedPath)) {
                return MovedTarget::at($storedPath, $row['id']);
            }
            if ($isInRun) {
                return MovedTarget::unknown();
            }
        }
        if ($isInRun && $deletedAt === null) {
            return MovedTarget::unknown();
        }

        // Rule 2 is the per-file event chain. It is preferred because it is unambiguous
        // rather than per-item. When the database does not answer about the file at the
        // chain's end, the target keeps its path, because the per-item fallback could then pick
        // another file than the one the chain names.
        $chainRead = $this->endOfEventChain($row['id'], $path)->log($this->resultHandler, __METHOD__);
        if ($chainRead->isFailure()) {
            return MovedTarget::unknown();
        }
        $end = $chainRead->getValue();
        if ($end !== null && $end['deleted_at'] === null && $end['file_path'] !== '' && self::isOnDisk($end['file_path'])) {
            return $removesFiles && !self::isSameContent($row, $end)
                ? MovedTarget::left(MovedTargetState::Replaced, $end['file_path'])
                : MovedTarget::at($end['file_path'], $end['id']);
        }
        if ($end !== null && $end['deleted_at'] !== null && in_array($end['deleted_reason'] ?? '', self::TRASH_REASONS, true)) {
            return MovedTarget::left(MovedTargetState::InTrash);
        }
        $reason = $row['deleted_reason'] ?? '';
        if ($deletedAt !== null && in_array($reason, self::TRASH_REASONS, true)) {
            return MovedTarget::left(MovedTargetState::InTrash);
        }
        if ($isInRun && in_array($reason, self::ENDED_REASONS, true)) {
            return MovedTarget::unknown();
        }

        // Rule 3 is the per-item fallback.
        return $this->byMediaItem($row, $path, $removesFiles);
    }

    /**
     * Walk `media_file_events` forward from $startId, and answer the row at the chain's end, or
     * null when nothing replaced the file. The caller's live and on-disk requirement is what
     * makes an unrecorded or failed rename, such as a stranded output, fail to resolve instead
     * of inventing a path the database cannot corroborate. A read of the chain's last file that
     * the database did not answer is a failure.
     *
     * @return Result<array{id: int, media_item_id: int, file_path: string, deleted_at: string|null, deleted_reason?: string, edge_hash?: string, file_size?: int, file_extension?: string}|null>
     */
    private function endOfEventChain(int $startId, string $originalPath): Result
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

        // Nothing replaced the file when the chain ends where it starts.
        return $current === $startId ? Result::success() : $this->mediaFileRepository->findMediaFileById($current);
    }

    /**
     * The file that took a file's place, among the live files of its item that are on the disk: the
     * one with its content, as a scan finds a file that moved, or the only one there, when that can
     * be a new version of it. A kept duplicate quality or a versioned copy makes the item
     * ambiguous, and ambiguity is a give-up rather than a guess.
     *
     * @param array{id: int, media_item_id: int, deleted_at?: string|null, edge_hash?: string, file_size?: int, file_extension?: string} $row
     */
    private function byMediaItem(array $row, string $path, bool $removesFiles): MovedTarget
    {
        if ($row['media_item_id'] < 1) {
            return MovedTarget::unknown();
        }

        $onDisk = [];
        foreach ($this->mediaFileRepository->findLiveFilesByMediaItemId($row['media_item_id']) as $candidate) {
            if ($candidate['file_path'] !== '' && $candidate['file_path'] !== $path && !isset($onDisk['/' . $candidate['file_path']]) && self::isOnDisk($candidate['file_path'])) {
                $onDisk['/' . $candidate['file_path']] = $candidate;
            }
        }
        $same = array_values(array_filter($onDisk, static fn(array $candidate): bool => self::isSameContent($row, $candidate)));
        if (count($same) === 1) {
            return MovedTarget::at($same[0]['file_path'], $same[0]['id']);
        }
        $only = array_values($onDisk)[0] ?? null;
        if ($only === null || count($onDisk) !== 1 || !self::canReplace($row, $only, $path)) {
            return MovedTarget::unknown();
        }

        return $removesFiles ? MovedTarget::left(MovedTargetState::Replaced, $only['file_path']) : MovedTarget::at($only['file_path'], $only['id']);
    }

    /**
     * Where a path is whose title folder was renamed with its rows kept, which leaves no row at the
     * old path. The Title History holds each folder a title had. A folder two titles had in turn
     * names neither, and the path must be there on the disk.
     */
    private function underARenamedTitleFolder(string $path): MovedTarget
    {
        $normalized = PathNormalizer::normalize($path);
        $parent = dirname($normalized);
        if (!array_key_exists($parent, $this->renamedFolders)) {
            $above = [$normalized];
            for ($folder = $normalized; ($up = dirname($folder)) !== $folder && $up !== '.' && $up !== ''; $folder = $up) {
                $above[] = $up;
            }
            $read = $this->titleHistoryRepository->foldersNow($above)->log($this->resultHandler, __METHOD__);
            $now = $read->isSuccess() ? $read->getValue() : [];
            $old = array_find($above, static fn(string $folder): bool => isset($now[$folder]));
            $this->renamedFolders[$parent] = $old === null ? null : ['old' => $old, 'new' => $now[$old]];
        }
        $renamed = $this->renamedFolders[$parent];
        if ($renamed === null || ($normalized !== $renamed['old'] && !str_starts_with($normalized, $renamed['old'] . '/'))) {
            return MovedTarget::unknown();
        }
        $now = $renamed['new'] . substr($normalized, strlen($renamed['old']));

        return self::isOnDisk($now) ? MovedTarget::at($now, 0) : MovedTarget::unknown();
    }

    /**
     * Log an accepted substitution and honor the per-path queue exclusivity that was keyed
     * on the old path. When another running job for this task now holds the resolved path,
     * this run must not proceed against it concurrently. It keeps the original missing
     * target so the run skips it, rather than letting two jobs mutate the same new file at
     * once. That is conservative by design, and there is no mid-run requeue.
     */
    private function accepted(string $oldPath, MovedTarget $target, string $taskKey, int $jobId): MovedTarget
    {
        if ($target->state !== MovedTargetState::Found) {
            return $target;
        }
        $conflict = $this->taskQueueRepository->hasActiveJobForPath($target->path, [$taskKey], [$jobId], true, onDisk: true)
            ->log($this->resultHandler, __METHOD__);
        if ($conflict->isFailure()) {
            $this->logger->warning(sprintf(
                'Queue lookup failed for %s. The original target %s is kept.',
                LogText::path($target->path),
                LogText::path($oldPath),
            ), LogCategory::forClass(self::class));
            return MovedTarget::unknown();
        }
        if ($conflict->getValue() === true) {
            $this->logger->info('Another running task holds the replacement file, so the original target is kept for skipping.', LogCategory::forClass(self::class));
            $this->logger->debug(sprintf('Replacement held: %s to %s.', LogText::path($oldPath), LogText::path($target->path)), LogCategory::forClass(self::class));
            return MovedTarget::left(MovedTargetState::HeldByAnotherRun, $target->path);
        }

        $this->logger->verbose('Resolved the moved or renamed target ' . LogText::path($oldPath) . ' to ' . LogText::path($target->path) . '.', LogCategory::forClass(self::class));

        return $target;
    }

    private static function isOnDisk(string $path): bool
    {
        return file_exists(WindowsLongPath::forPhp($path));
    }

    /**
     * Whether two rows hold the same bytes, as a scan tells a moved file: one edge hash and one size.
     *
     * @param array{edge_hash?: string, file_size?: int} $one
     * @param array{edge_hash?: string, file_size?: int} $other
     */
    private static function isSameContent(array $one, array $other): bool
    {
        return ($one['edge_hash'] ?? '') !== '' && ($one['edge_hash'] ?? '') === ($other['edge_hash'] ?? '') && ($one['file_size'] ?? 0) === ($other['file_size'] ?? 0);
    }

    /**
     * Whether the candidate can be a new version of the file: of the same kind, and found when the
     * file left or later. A row that says neither, as an old one does, rules nothing out.
     *
     * @param array{deleted_at?: string|null, file_extension?: string} $row
     * @param array{file_path: string, created_at?: string, file_extension?: string} $candidate
     */
    private static function canReplace(array $row, array $candidate, string $path): bool
    {
        $was = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $is = strtolower(pathinfo($candidate['file_path'], PATHINFO_EXTENSION));
        if ($was !== $is && !(FileTypeService::isPrimaryMediaExtension($was) && FileTypeService::isPrimaryMediaExtension($is))) {
            return false;
        }
        $found = DbClock::parse($candidate['created_at'] ?? '');
        $left = DbClock::parse($row['deleted_at'] ?? '') ?? time();

        return $found === null || $found >= $left - self::REPLACED_WITHIN_SECONDS;
    }
}
