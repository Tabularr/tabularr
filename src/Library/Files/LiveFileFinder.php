<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Library\Models\MediaFile;

/**
 * Finds the live file that stands where another one was, by what the library recorded and never by
 * a file's name.
 *
 * A task that writes a video again installs it as a new `media_files` row, so whatever named the
 * old row, such as an open page, names a file that is gone. {@see replacementOf()} follows the
 * events that link such rows. {@see currentOf()} answers for an open page, and finds an upgrade by
 * Sonarr or Radarr too, which no event links: the new file belongs to the same media item and came
 * when the old one left. A file that went to the trash, was split, or was joined into another has
 * no file in its place.
 */
final readonly class LiveFileFinder
{
    /**
     * The replacements followed from one file. It guards against a cycle rather than bounding a real
     * lineage: the event log is append-only and does not loop, and an unbounded walk would hang a request.
     */
    private const int MAX_HOPS = 64;

    /**
     * How long before a file left the file that replaced it can have been found, in seconds. A media
     * manager places an upgrade before it removes the old file, and a scan can read the two hours apart.
     */
    private const int REPLACED_WITHIN_SECONDS = 86400;

    /** The reasons a row can leave with that no other file of its item answers for. */
    private const array ENDED_REASONS = [DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED, DeleteReason::CONSUMED, DeleteReason::JOINED];

    public function __construct(
        private MediaFileRepository $files,
        private MediaFileEventRepository $events,
        private LoggerInterface $logger,
    ) {}

    /**
     * The files that took the place of `$mediaFileId` one after the other, the live one last, or an
     * empty list for a file that is live, that nothing replaced, or that the library never had. A
     * row the database did not answer about is a failure.
     *
     * @return Result<list<MediaFile>>
     */
    public function currentOf(int $mediaFileId): Result
    {
        $read = $this->files->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt === null || in_array($file->deletedReason, self::ENDED_REASONS, true)) {
            return self::line([]);
        }
        $line = [];
        $replacement = $this->walk($file, $line);
        if ($replacement->isFailure()) {
            return $replacement;
        }
        $last = $line === [] ? $file : $line[count($line) - 1];
        if ($replacement->getValue() === null) {
            $successor = $this->ofTheSameItem($last);
            if ($successor->isFailure()) {
                return $successor;
            }
            $found = $successor->getValue();
            if ($found === null) {
                return self::line([]);
            }
            $line[] = $found;
        }

        return self::line($line);
    }

    /**
     * Where the file that stood at `$path` is by what the library recorded: its copy in the trash, or the live file
     * in its place. An empty text when it is still listed there, or when the library never had it or lost it.
     *
     * @return Result<string>
     */
    public function placeOf(string $path): Result
    {
        $listed = $this->files->findMediaFileIdentityByPath($path);
        if ($listed->isFailure()) {
            return $listed;
        }
        $id = $listed->getValue()['id'] ?? 0;
        $read = $this->files->findFileById($id);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt === null) {
            return Result::successWithString('', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (($file->trashedPath ?? '') !== '') {
            return Result::successWithString($file->trashedPath, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $line = $this->currentOf($id);

        return $line->isFailure() ? $line : Result::successWithString(array_last($line->getValue())->filePath ?? '', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live file that the recorded events put in this version's place, or null.
     *
     * It walks `media_file_events` forward one replacement at a time until it reaches a row that is
     * still live. That log is durable and outlives the per-run task history. Restoring v1 while v3 is
     * live therefore displaces v3 rather than v2, which is what restoring an old node of the timeline
     * means.
     *
     * A row the database did not answer about is a failure, because a Restore that read it as no
     * successor would put the version back over a live file without moving that file aside.
     *
     * @return Result<MediaFile|null>
     */
    public function replacementOf(MediaFile $version): Result
    {
        $line = [];

        return $this->walk($version, $line);
    }

    /**
     * @param list<MediaFile> $line Each file on the way, the live one included.
     * @param-out list<MediaFile> $line
     * @return Result<MediaFile|null>
     */
    private function walk(MediaFile $version, array &$line): Result
    {
        $line = [];
        $currentId = $version->id;
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $replacement = $this->events->findForwardReplacement($currentId);
            if ($replacement->isFailure()) {
                return $replacement;
            }
            $nextId = $replacement->getValue();
            if ($nextId === null || $nextId === $version->id) {
                return self::successor(null);
            }
            $nextRead = $this->files->findFileById($nextId);
            if ($nextRead->isFailure()) {
                return $nextRead;
            }
            $next = $nextRead->getValue();
            if ($next === null) {
                return self::successor(null);
            }
            $line[] = $next;
            if ($next->deletedAt === null) {
                return self::successor($next);
            }
            if ($next->deletedReason === DeleteReason::CHANGED) {
                $newestRead = $this->newestRowAtPathOf($next, $version->id);
                if ($newestRead->isFailure()) {
                    return $newestRead;
                }
                $newest = $newestRead->getValue();
                if ($newest === null) {
                    return self::successor(null);
                }
                $line[] = $newest;
                if ($newest->deletedAt === null) {
                    return self::successor($newest);
                }
                $nextId = $newest->id;
            }

            $currentId = $nextId;
        }

        $this->logger->warning(sprintf(
            'Gave up walking the lineage of media_file_id=%d after %s hops.',
            $version->id,
            CountFormatter::format(self::MAX_HOPS),
        ), LogCategory::forClass(self::class));

        return self::successor(null);
    }

    /**
     * The newest row of the path a changed file had, or null when that is the changed row itself
     * or `$versionId`. A scan that reads a file as changed closes its row and gives the path a new
     * one, and writes no event between them, so the path is the only link from the old row to the
     * new one. A row the database did not answer about is a failure.
     *
     * @return Result<MediaFile|null>
     */
    public function newestRowAtPathOf(MediaFile $changed, int $versionId): Result
    {
        $identity = $this->files->findMediaFileIdentityByPath($changed->filePath);
        if ($identity->isFailure()) {
            return $identity;
        }
        $newestRead = $this->files->findFileById($identity->getValue()['id'] ?? 0);
        if ($newestRead->isFailure()) {
            return $newestRead;
        }
        $newest = $newestRead->getValue();

        return self::successor($newest === null || $newest->id === $changed->id || $newest->id === $versionId ? null : $newest);
    }

    /**
     * The live file of the same media item that took this one's place, when the item has one that
     * can have: the new row of a path that changed, the one file with its content, or the only
     * file there is. Two versions side by side answer for neither.
     *
     * @return Result<MediaFile|null>
     */
    private function ofTheSameItem(MediaFile $file): Result
    {
        if ($file->deletedReason === DeleteReason::CHANGED) {
            $newest = $this->newestRowAtPathOf($file, $file->id);
            if ($newest->isFailure() || $newest->getValue()?->deletedAt === null && $newest->getValue() !== null) {
                return $newest;
            }
        }
        if ($file->mediaItemId < 1 || in_array($file->deletedReason, self::ENDED_REASONS, true)) {
            return self::successor(null);
        }
        $row = [
            'deleted_at' => $file->deletedAt,
            'edge_hash' => $file->edgeHash ?? '',
            'file_size' => $file->fileSize,
            'file_extension' => $file->fileExtension,
        ];
        $live = $this->files->findLiveFilesByMediaItemId($file->mediaItemId);
        $kind = array_values(array_filter($live, static fn(array $candidate): bool => self::isSameKind($file->filePath, $candidate['file_path'])));
        $same = array_values(array_filter($kind, static fn(array $candidate): bool => self::isSameContent($row, $candidate)));
        $found = match (true) {
            count($same) === 1 => $same[0],
            count($kind) === 1 && self::canReplace($row, $kind[0], $file->filePath) => $kind[0],
            default => null,
        };

        return $found === null ? self::successor(null) : $this->files->findFileById($found['id']);
    }

    /**
     * Whether two rows hold the same bytes, as a scan tells a moved file: one edge hash and one size.
     *
     * @param array{edge_hash?: string, file_size?: int} $one
     * @param array{edge_hash?: string, file_size?: int} $other
     */
    public static function isSameContent(array $one, array $other): bool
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
    public static function canReplace(array $row, array $candidate, string $path): bool
    {
        if (!self::isSameKind($path, $candidate['file_path'])) {
            return false;
        }
        $found = DbClock::parse($candidate['created_at'] ?? '');
        $left = DbClock::parse($row['deleted_at'] ?? '') ?? time();

        return $found === null || $found >= $left - self::REPLACED_WITHIN_SECONDS;
    }

    /** Whether one file can stand for the other: two videos or songs, or two files of one extension. */
    private static function isSameKind(string $path, string $other): bool
    {
        $was = strtolower(FileExtension::of($path));
        $is = strtolower(FileExtension::of($other));

        return $was === $is || (FileTypeService::isPrimaryMediaExtension($was) && FileTypeService::isPrimaryMediaExtension($is));
    }

    /** @return Result<MediaFile|null> */
    private static function successor(?MediaFile $file): Result
    {
        return Result::successWithNullableObject($file, MediaFile::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<MediaFile> $files
     * @return Result<list<MediaFile>>
     */
    private static function line(array $files): Result
    {
        return Result::successWithArray($files, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
