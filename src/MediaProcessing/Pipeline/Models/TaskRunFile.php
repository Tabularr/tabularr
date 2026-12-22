<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

use App\Core\Exceptions\FileNotFoundException;
use App\Core\Files\FileExtension;
use App\Core\Files\FileStamp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\TrashCopyTrack;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;

#[ScriptTaskApi('The file processItem() receives.')]
class TaskRunFile
{
    private readonly string $dirName;
    private readonly string $baseName;
    private readonly string $fileName;
    private readonly string $extension;
    private ?int $modifiedTimeSeconds;
    private ?int $fileSize;

    /**
     * The install or rename transition recorded by FileInstaller when a mutating task
     * rewrites this file. realPath stays the immutable input identity, which per-path
     * locks, __originalPath and run-history keys depend on. The post-install path lives
     * here, so OutputFileReconciler can trace the old file to the new one from a fact.
     */
    private ?FileReplacement $replacement = null;

    /**
     * Whether this run holds the item's output in Staged Files rather than installing it.
     * The batch processor sets it before the task runs, and FileInstaller reads it.
     */
    private bool $holdsOutput = false;

    /**
     * Reports progress for this file's transfer hops.
     * The batch processor sets it before the task runs, and FileInstaller reads it.
     * @var (\Closure(string $label, int $bytesDone, int $bytesTotal): void)|null
     */
    private ?\Closure $transferProgressCallback = null;

    /** The output FileInstaller held for Staged Files, until the batch processor takes it. */
    private ?HeldOutput $heldOutput = null;

    /** The size of the copy that gave this file a name of its own, or null when its links stand. */
    private ?int $brokenHardLinkBytes = null;

    /**
     * The item's file as it was when the task claimed it, which an install compares before the
     * file goes to the trash. Null when nothing claimed it.
     */
    private ?FileStamp $originalAsRead = null;

    /** @var array<string, mixed> */
    private array $itemData = [];

    // Database identity, lazy-loaded through a resolver.
    private bool $dbIdentityResolved = false;
    private ?int $mediaFileId = null;
    /** @var list<int> */
    private array $mediaEntryIds = [];
    private ?int $libraryId = null;
    private ?string $titlePath = null;

    /** @var (\Closure(): (array<string,mixed>|null))|null */
    private ?\Closure $dbIdentityResolver = null;

    // Processing group ids, stamped by BatchProcessor at discovery time.
    private ?int $singleGroupId = null;
    private ?int $seasonGroupId = null;
    private ?int $titleGroupId = null;
    private ?int $directoryGroupId = null;
    private ?int $allGroupId = null;

    public function __construct(private readonly string $realPath)
    {
        // A file that waits for its place, or a trash copy, is named for its format before the
        // ending its name adds.
        $realName = FileExtension::realName($this->realPath);
        $this->dirName = dirname($this->realPath);
        $this->baseName = basename($this->realPath);
        $this->fileName = pathinfo($realName, PATHINFO_FILENAME);
        $this->extension = strtolower(FileExtension::of($realName));
        $this->modifiedTimeSeconds = null;
        $this->fileSize = null;
    }

    // Database identity, lazy loading.

    /**
     * Attach a resolver that fetches the database identity row on first access. The closure
     * returns an associative array holding media_file_id, media_entry_ids, library_id and
     * title_path, or null when the file is not tracked.
     *
     * @param \Closure(): (array<string,mixed>|null) $resolver
     */
    public function setDbIdentityResolver(\Closure $resolver): void
    {
        $this->dbIdentityResolver = $resolver;
        $this->dbIdentityResolved = false;
    }

    public function getMediaFileId(): ?int
    {
        $this->resolveDbIdentity();
        return $this->mediaFileId;
    }

    /** @return list<int> */
    public function getMediaEntryIds(): array
    {
        $this->resolveDbIdentity();
        return $this->mediaEntryIds;
    }

    public function getPrimaryMediaEntryId(): ?int
    {
        $this->resolveDbIdentity();
        return $this->mediaEntryIds[0] ?? null;
    }

    public function getLibraryId(): ?int
    {
        $this->resolveDbIdentity();
        return $this->libraryId;
    }

    public function getTitlePath(): ?string
    {
        $this->resolveDbIdentity();
        return $this->titlePath;
    }

    // Processing group ids, set by BatchProcessor and read by group-completion hooks.

    public function getSingleGroupId(): ?int
    {
        return $this->singleGroupId;
    }

    public function getSeasonGroupId(): ?int
    {
        return $this->seasonGroupId;
    }

    public function getTitleGroupId(): ?int
    {
        return $this->titleGroupId;
    }

    public function getDirectoryGroupId(): ?int
    {
        return $this->directoryGroupId;
    }

    public function getAllGroupId(): ?int
    {
        return $this->allGroupId;
    }

    public function setSingleGroupId(?int $id): void
    {
        $this->singleGroupId = $id;
    }

    public function setSeasonGroupId(?int $id): void
    {
        $this->seasonGroupId = $id;
    }

    public function setTitleGroupId(?int $id): void
    {
        $this->titleGroupId = $id;
    }

    public function setDirectoryGroupId(?int $id): void
    {
        $this->directoryGroupId = $id;
    }

    public function setAllGroupId(?int $id): void
    {
        $this->allGroupId = $id;
    }

    private function resolveDbIdentity(): void
    {
        if ($this->dbIdentityResolved) {
            return;
        }
        $this->dbIdentityResolved = true;
        if ($this->dbIdentityResolver === null) {
            return;
        }
        $row = ($this->dbIdentityResolver)();
        if (!is_array($row) || $row === []) {
            return;
        }
        $this->applyIdentityRow($row);
    }

    /**
     * Decodes the entry links before the lazy resolver hands its row to the item.
     * @param array<string, mixed> $row
     * @return Result<array<string, mixed>>
     */
    public static function identityFromRow(array $row): Result
    {
        $row['media_entry_ids'] = self::decodeEntryIds($row['media_entry_ids'] ?? [], $problem);
        $message = $problem === null ? '' : StoredJsonProblem::row('media_entry_items aggregate', 'media_entry_ids', RowCast::int($row['media_file_id'] ?? null), $problem, 'no entry IDs');
        return Result::successWithArray($row, $message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return array<int|string, mixed> */
    private static function decodeEntryIds(mixed $entryIds, ?string &$problem): array
    {
        $problem = null;
        if (is_string($entryIds)) {
            $decoded = Json::decodeValue($entryIds, $jsonError);
            if ($jsonError !== null || !is_array($decoded)) {
                $problem = $jsonError ?? 'Expected an array or object.';
            }
            $entryIds = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($entryIds)) {
            $entryIds = [];
        }
        return $entryIds;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function applyIdentityRow(array $row): void
    {
        /** @var int|string|null $v */
        $v = $row['media_file_id'] ?? null;
        $this->mediaFileId = $v !== null ? (int) $v : null;

        // media_entry_ids is empty for title-level items; populated links identify entries.
        /** @var int|string|null $v */
        $entryIds = $row['media_entry_ids'] ?? [];
        if (!is_array($entryIds)) {
            $entryIds = [];
        }
        $this->mediaEntryIds = array_values(array_filter(
            array_map(static fn(mixed $entryId): int => RowCast::int($entryId), $entryIds),
            static fn(int $entryId): bool => $entryId > 0,
        ));

        /** @var int|string|null $v */
        $v = $row['library_id'] ?? null;
        $this->libraryId = $v !== null ? (int) $v : null;

        /** @var int|string|null $v */
        $v = $row['title_path'] ?? null;
        $this->titlePath = $v !== null ? (string) $v : null;
    }

    // Filesystem properties.

    public function getRealPath(): string
    {
        return $this->realPath;
    }

    // File-mutation transition, recorded by FileInstaller and read by the reconciler.

    /**
     * Record the install or rename transition for this file. It is write-once with a chain
     * rule. A first record is stored as it arrives. A second is accepted only when its
     * originalPath equals the currently installed path, which is multi-pass processing
     * within one processItem(), such as a remux followed by a subtitle embed, and it
     * collapses to the first origin paired with the latest installed path. Any other second
     * write is two uncoordinated installs clobbering each other, which the per-file mutex
     * exists to prevent, and it returns a loud failure.
     *
     * @return Result<null>
     */
    public function recordReplacement(FileReplacement $replacement): Result
    {
        if ($this->replacement === null) {
            $this->replacement = $replacement;
            return Result::success('Replacement recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($replacement->originalPath !== $this->replacement->installedPath) {
            return Result::invalidArgumentFailure(sprintf(
                'Conflicting replacement for %s: already installed at %s but a new '
                . 'install claims origin %s. Two uncoordinated mutations affect the same file.',
                LogText::path($this->realPath),
                LogText::path($this->replacement->installedPath),
                LogText::path($replacement->originalPath),
            ), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $this->replacement = $this->replacement->chainedWith($replacement);
        return Result::success('Replacement chained.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    public function getReplacement(): ?FileReplacement
    {
        return $this->replacement;
    }

    /** Records that the file left its other hard links behind, and the bytes its own copy takes. */
    public function recordBrokenHardLink(int $bytes): void
    {
        $this->brokenHardLinkBytes = max(0, $bytes);
    }

    public function getBrokenHardLinkBytes(): ?int
    {
        return $this->brokenHardLinkBytes;
    }

    /** Notes the item's file as it is now, as the file the task's tool reads. */
    public function noteOriginalAsRead(): void
    {
        $this->originalAsRead = FileStamp::of($this->getEffectivePath());
    }

    /** Notes the item's file again after the app itself changed it, when it was noted before. */
    public function noteOwnChange(): void
    {
        if ($this->originalAsRead !== null) {
            $this->noteOriginalAsRead();
        }
    }

    /** The item's file as the task claimed it, or null when nothing claimed it. */
    public function originalAsRead(): ?FileStamp
    {
        return $this->originalAsRead;
    }

    public function setHoldsOutput(bool $holdsOutput): void
    {
        $this->holdsOutput = $holdsOutput;
    }

    public function holdsOutput(): bool
    {
        return $this->holdsOutput;
    }

    /** @param (\Closure(string $label, int $bytesDone, int $bytesTotal): void)|null $callback */
    public function setTransferProgressCallback(?\Closure $callback): void
    {
        $this->transferProgressCallback = $callback;
    }

    /** @return (\Closure(string $label, int $bytesDone, int $bytesTotal): void)|null */
    public function getTransferProgressCallback(): ?\Closure
    {
        return $this->transferProgressCallback;
    }

    /**
     * Record the output FileInstaller held instead of installing. It is write-once, because
     * a second install in one processItem() would read the untouched original and discard
     * the first output's work.
     *
     * @return Result<null>
     */
    public function holdOutput(HeldOutput $output): Result
    {
        if ($this->heldOutput !== null) {
            return Result::invalidArgumentFailure(sprintf(
                'A second output for %s cannot be held, because it was made from the original '
                . NameMark::fromStars('rather than from the first output. Run this task with *Finished Output* set to *Install*.'),
                LogText::path($this->realPath),
            ), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $this->heldOutput = $output;
        return Result::success('Output held.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The held output, which is cleared so it is settled exactly once. */
    public function takeHeldOutput(): ?HeldOutput
    {
        $output = $this->heldOutput;
        $this->heldOutput = null;

        return $output;
    }

    /**
     * The path the file lives at right now: the installed path when a mutation has been
     * recorded, otherwise the immutable input path. Use this rather than realPath when a
     * reader needs the current on-disk location after processing.
     */
    public function getEffectivePath(): string
    {
        if ($this->replacement === null) {
            return $this->realPath;
        }
        return $this->replacement->installedPath;
    }

    public function getDirName(): string
    {
        return $this->dirName;
    }

    public function getBaseName(): string
    {
        return $this->baseName;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    /**
     * Return the file's modification timestamp in whole Unix seconds.
     */
    public function getModifiedTime(): int
    {
        if ($this->modifiedTimeSeconds === null) {
            $modifiedTime = @filemtime(WindowsLongPath::forPhp($this->realPath));
            if ($modifiedTime === false) {
                /** @phpstan-ignore throw.outsideBootstrap */
                throw new FileNotFoundException('File does not exist.');
            }
            $this->modifiedTimeSeconds = $modifiedTime;
        }
        return $this->modifiedTimeSeconds;
    }

    /** @phpstan-impure */
    public function getFileSize(): int
    {
        if ($this->fileSize === null) {
            $fileSize = @filesize(WindowsLongPath::forPhp($this->realPath));
            if ($fileSize === false) {
                return 0;
            }
            $this->fileSize = (int) $fileSize;
            return $this->fileSize;
        }
        return $this->fileSize;
    }

    // Item data, an arbitrary task-level key and value bag.



    public function getItemDataValue(string $key, mixed $default = null): mixed
    {
        return $this->itemData[$key] ?? $default;
    }

    public function setItemDataValue(string $key, mixed $value): void
    {
        $this->itemData[$key] = $value;
    }

    /**
     * Appends one copy this run kept in the trash. TaskRunHistory records the entries in
     * `task_trash_copies` and in the file's `media_file_events` row.
     *
     * @param string $role One of 'original', 'original_subtitle', 'extracted_subtitle',
     *     'cleaned_subtitle', 'converted_subtitle', 'fixed_audio', 'replaced', 'failed_output'. Adding one means
     *     adding it to {@see \App\Library\Files\TrashCopyRole} and to
     *     `TrashCopyRoleVocabulary` too, or the monitor shows the raw key.
     * @param string $filename The copy's path relative to the configured trash root, such as
     *     `CleanSubtitleFiles/Show (2019)/Season 01/Show - S01E01.en.ORIGINAL.srt`, or absolute
     *     for a library's `.trash`, as {@see \App\Library\Cleanup\TrashPathProvider::toTrashRelative()}
     *     gives it.
     * @param int|null $track Overall stream_order (mkvmerge track index); null for a whole file.
     * @param string|null $originalPath The library file the copy holds the bytes of, which
     *     Restore puts it back over. Null for a track taken out of a container, which never had
     *     a place in the library.
     * @param TrashCopyTrack|null $trackInfo The subtitle track a per-track copy holds.
     */
    public function addTrashFile(string $role, string $filename, ?int $track = null, ?string $originalPath = null, ?TrashCopyTrack $trackInfo = null): void
    {
        /** @var list<array{role: string, filename: string, track: int|null, original_path: string|null, track_info: array{language: string, format: string, forced: bool, sdh: bool}|null}> $existing */
        $existing = $this->itemData['__trash_files'] ?? [];
        $existing[] = [
            'role'          => $role,
            'filename'      => $filename,
            'track'         => $track,
            'original_path' => $originalPath,
            'track_info'    => $trackInfo?->toArray(),
        ];
        $this->itemData['__trash_files'] = $existing;
    }

    /** How many copies this run kept in the trash for the file so far. */
    public function trashFileCount(): int
    {
        $existing = $this->itemData['__trash_files'] ?? [];

        return is_array($existing) ? count($existing) : 0;
    }

    /**
     * Takes back the copies of the file's tracks this run kept in the trash after the first `$kept`,
     * as a step that kept them and then left the file as it was does. A copy of the file itself
     * names no track and is never taken back, and a copy `$takeBack` cannot take back keeps its
     * record, so the Trash page still lists the file that stays.
     *
     * @param \Closure(string): bool $takeBack Takes back the copy an entry's `filename` names.
     */
    public function takeBackTrackCopies(int $kept, \Closure $takeBack): void
    {
        $existing = $this->itemData['__trash_files'] ?? [];
        if (!is_array($existing) || count($existing) <= $kept) {
            return;
        }
        $left = array_slice($existing, 0, $kept);
        foreach (array_slice($existing, $kept) as $entry) {
            if (!is_array($entry) || !isset($entry['track']) || !is_string($entry['filename'] ?? null) || !$takeBack($entry['filename'])) {
                $left[] = $entry;
            }
        }
        if ($left === []) {
            unset($this->itemData['__trash_files']);

            return;
        }
        $this->itemData['__trash_files'] = $left;
    }

    /**
     * Records the subtitle tracks a mux wrote into this video, which the run's report lists. A
     * track recorded again at the same place takes the place of the earlier record, because the
     * later mux wrote the text the video now holds there.
     *
     * @param list<WrittenSubtitleTrack> $tracks
     */
    public function addWrittenSubtitleTracks(array $tracks): void
    {
        $recorded = [];
        foreach ($this->writtenSubtitleTracks() as $track) {
            $recorded[$track->ordinal] = $track;
        }
        foreach ($tracks as $track) {
            $recorded[$track->ordinal] = $track;
        }
        ksort($recorded);
        $this->itemData['__written_subtitle_tracks'] = array_map(static fn(WrittenSubtitleTrack $track): array => $track->toArray(), array_values($recorded));
    }

    /**
     * The subtitle tracks the muxes of this run wrote into this video, by their place.
     *
     * @return list<WrittenSubtitleTrack>
     */
    public function writtenSubtitleTracks(): array
    {
        $stored = $this->itemData['__written_subtitle_tracks'] ?? [];
        $tracks = [];
        foreach (is_array($stored) ? $stored : [] as $entry) {
            $track = is_array($entry) ? WrittenSubtitleTrack::fromArray($entry) : null;
            if ($track !== null) {
                $tracks[] = $track;
            }
        }

        return $tracks;
    }
}
