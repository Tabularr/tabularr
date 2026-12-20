<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\FileTypeService;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferFailure;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\SplitEvent;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Models\MediaFile;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashReader;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;

/**
 * The single authority for undoing a file change the app made, putting a superseded or trashed
 * version's bytes back where they came from and making its `media_files` row the live one.
 *
 * Restoring is a filesystem operation with a database consequence, in that order, which is
 * what this class encodes. A database-only rollback that clears `deleted_at` on the original
 * row and soft-deletes the replacement cannot work, because the install swap means the
 * original is no longer at that path:
 * {@see \App\MediaProcessing\Pipeline\Services\FileInstaller} moves it to the trash directory
 * before the new version lands there.
 *
 * The sequence is:
 *
 * 1. Resolve where the version's bytes are, through {@see TrashSourceResolver}.
 * 2. Move whatever stands in the way to the trash, which is the live successor, found by
 *    walking the lineage because a rename usually leaves it at a different path, and anything
 *    squatting on the destination. Each records its own `trashed_path`, so the restore is
 *    itself undoable.
 * 3. Move the bytes back.
 * 4. Apply the database transition atomically through
 *    {@see MediaFileLifecycleRepository::restoreTrashedVersion()}.
 * 5. Snapshot the MediaInfo of the retired successor and drop its regenerable data, refresh
 *    mediainfo for the restored row, and write a durable `media_file_events` row so the
 *    restore appears in the file-history timeline as an event of its own.
 *
 * Steps 2 and 3 are ordered so a failure destroys no data. The displaced file is in the trash
 * rather than deleted before anything overwrites its path, and a failed restore move puts the
 * displaced file straight back.
 *
 * @phpstan-type Displacement array{media_file_id?: int, path?: string, trash_path?: string, squatter_media_file_id?: int, squatter_trash_path?: string, split_parts?: array<int, string>, split_subtitles?: list<int>, moves: array<string, string>}
 */
class FileRestoreService
{
    /** `media_file_events.kind` written when a version is put back. */
    public const string EVENT_RESTORED = 'restored';

    /**
     * The replacement hops followed when looking for a version's live successor. It guards
     * against a cycle rather than bounding a real lineage: the event log is append-only and
     * does not loop, and an unbounded walk here would hang a request.
     */
    private const int MAX_LINEAGE_HOPS = 64;

    public function __construct(
        private readonly MediaFileRepository        $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaFileEventRepository   $mediaFileEventRepository,
        private readonly TrashSourceResolver        $trashSourceResolver,
        private readonly TrashPathProvider          $trashPathProvider,
        private readonly RegenerableFileDataCleaner $regenerableCleaner,
        private readonly MediaInfoService           $mediainfoService,
        private readonly FileTransfer               $fileTransfer,
        private readonly WritePolicy                $writePolicy,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly RestoreCompletionQueue     $completionQueue,
        private readonly RunOptions                 $runOptions,
        private readonly MediaInfoHistory           $mediaInfoHistory,
        private readonly EdgeHashFiller             $edgeHashFiller,
        private readonly TitleTagPolicyService      $titleTagPolicies,
        private readonly RestoredSidecars           $restoredSidecars,
        private readonly EdgeHashReader             $edgeHashReader,
        private readonly RestoredNfoFiles           $restoredNfoFiles,
        private readonly WaitingOutputs             $waitingOutputs,
        private readonly ?SubtitleChecks            $subtitleChecks = null,
    ) {}

    /**
     * Restores one version by its `media_files.id`.
     *
     * A version a split cut into parts takes back the subtitle files the split sent to the trash
     * with it, and `subtitles` says which came back and which stay in the trash, in a sentence a
     * person reads, or is empty when the version had none.
     *
     * @param TrashFolder $trashFolder The folder of the restoring task, which holds every file the
     *     restore moves out of the way, so the copy that stood at the destination can itself
     *     be restored later.
     * @param string|null $trashedBasename Legacy hint forwarded to the resolver. It is the
     *     trash path a run recorded in `task_trash_copies`, used only when the row predates
     *     `media_file_trash_entries`.
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string, subtitles: string}>
     */
    public function restore(int $mediaFileId, TrashFolder $trashFolder, ?string $trashedBasename = null): Result
    {
        return $this->restoreVersion($mediaFileId, $trashFolder, $trashedBasename, false);
    }

    /**
     * Restores one version, as {@see restore()} describes. `$alongside` is true for a subtitle
     * file put back with the video it belongs to, whose restore leaves telling the media
     * managers and the media servers to the video's.
     *
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string, subtitles: string}>
     */
    private function restoreVersion(int $mediaFileId, TrashFolder $trashFolder, ?string $trashedBasename, bool $alongside): Result
    {
        if ($mediaFileId < 1) {
            return Result::invalidArgumentFailure('A media_file ID is required.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $version = $read->getValue();
        if ($version === null) {
            return Result::fileNotFoundFailure(
                'Tabularr has no record of this version.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($version->deletedAt === null) {
            return Result::invalidArgumentFailure(
                'This version is already the live file, so there is nothing to restore.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The stored path is used as recorded, because a name may end in a space.
        $destination = $version->filePath;
        if (PathNormalizer::isBlank($destination)) {
            return Result::invalidArgumentFailure(
                'The record of this version has no path to restore to.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A restore puts back the exact original name, so the name limit is its only check.
        $overlong = LongNamePolicy::exactNameRefusal($destination);
        if ($overlong !== '') {
            return Result::invalidArgumentFailure('This file cannot be restored. ' . $overlong, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Library access, before the trash copy is even looked for. A restore puts the
        // user's file back where it came from, which is a write into the library the
        // setting is about. The endpoint renders this message on the Restore button.
        $verdict = $this->writePolicy->verdictFor($destination);
        if ($verdict->isRefused()) {
            return Result::invalidArgumentFailure(
                'This file cannot be restored: ' . $verdict->message,
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A restore that ended while it finished a stopped move left the trash copy under another
        // name beside its old one, and it takes its name back here, so the resolver finds it.
        if (!$this->runOptions->isDryRun() && $version->trashedPath !== null && $version->trashedPath !== '') {
            $this->fileTransfer->forgetFormerName($version->trashedPath, $destination);
            $this->fileTransfer->putBackSetAsideSource($version->trashedPath, new TransferOptions(preserveMtime: true, label: 'restore'))
                ->log($this->resultHandler, __METHOD__);
        }

        $source = $this->trashSourceResolver->resolve($version, $trashedBasename);
        if ($source === null && !$this->runOptions->isDryRun()) {
            $movedBack = $this->wasMovedBackByAStoppedRestore($version, $destination);
            if ($movedBack->isFailure()) {
                return $movedBack;
            }
            if ($movedBack->getValue()) {
                return $this->finishStoppedRestore($version, $destination, $trashFolder, $alongside);
            }
        }
        if ($source === null) {
            return Result::fileNotFoundFailure(
                $version->trashedPath === null
                    ? 'No copy of this version is left, so it cannot be restored.'
                    : 'The original file is no longer available. It is not at its '
                    . 'recorded trash location and was not found in the trash folder.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (PathNormalizer::equalsOnDisk($source->path, $destination)) {
            return Result::invalidArgumentFailure(
                'The original is already where it belongs, so there is nothing to restore. Scan its library to list it again.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('The file would be restored to ' . $destination . '.');
        }

        $folder = $this->fileTransfer->createDirectory(dirname($destination))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('Could not create the folder to restore into: ' . LogText::path(dirname($destination)))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }

        // A restore to another disk that stopped after its copy took the name left the copy's
        // bytes at the destination, and this one finishes that move rather than setting the copy
        // aside as somebody else's file.
        $options = new TransferOptions(preserveMtime: true, label: 'restore');
        $successor = $this->liveSuccessorOf($version);
        if ($successor->isFailure()) {
            return $successor;
        }
        // The row of the file at the destination is read before anything moves, because a file
        // set aside while its row stays live would be listed in the library from the trash.
        $atDestination = $this->mediaFileRepository->findLiveFileByPath($destination);
        if ($atDestination->isFailure()) {
            return $atDestination;
        }
        $stopped = $successor->getValue() === null
            && $atDestination->getValue() === null
            && $this->fileTransfer->isStoppedMove($source->path, $destination);

        // Step 2 clears the destination, keeping whatever is there.
        $displacement = $stopped
            ? Result::successWithArray(['moves' => []])
            : $this->displaceOccupant($destination, $version, $source->path, $trashFolder, RowCast::int($atDestination->getValue()['media_file_id'] ?? 0));
        if ($displacement->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($displacement))->withCause($displacement);
        }
        /** @var Displacement $displaced */
        $displaced = $displacement->getValue();

        // Step 3 puts the bytes back.
        // preserveMtime, because a restore relocates a file rather than producing a new one.
        // This is the file the library used to hold, and dating it to the moment of the
        // restore would make the next scan re-enrich it from scratch, because
        // {@see \App\Library\Scanner\FileChangeClassifier} calls a file unchanged only
        // when its size and mtime still match its row. A same-device restore keeps the mtime,
        // and this makes the cross-device one behave the same.
        $moveResult = ($stopped
            ? $this->fileTransfer->finishStoppedMove($source->path, $destination, $options)
            : $this->fileTransfer->move($source->path, $destination, $options))
            ->log($this->resultHandler, __METHOD__);
        if ($moveResult->isFailure()) {
            $this->undoDisplacement($displaced);
            return Result::fileSystemFailure(
                'Could not move the original back into place: ' . TransferFailure::readerText($moveResult),
            )->withCause($moveResult)->withCategory(LogCategory::forClass(self::class));
        }

        $this->takeRecordedTime($destination, $version);

        // The move succeeded, so every displaced file stays in the trash, because a database
        // failure below does not undo the moves. A tracked squatter's row is retired now
        // rather than during displacement, where a failed move and an undoDisplacement() that
        // puts the squatter back would leave a soft-deleted row pointing at a live file.
        $squatterId = $displaced['squatter_media_file_id'] ?? 0;
        if ($squatterId > 0) {
            $deleted = $this->mediaFileLifecycleRepository->softDeleteFile(
                $squatterId,
                DbClock::now(),
                DeleteReason::ROLLED_BACK,
                $displaced['squatter_trash_path'] ?? null,
            )->log($this->resultHandler, __METHOD__);
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }
        // The parts of a split and their subtitles are retired the same way, each with the trash
        // path it went to, so each can be put back on its own later.
        foreach ($displaced['split_parts'] ?? [] as $partId => $partTrashPath) {
            $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($partId, DbClock::now(), DeleteReason::ROLLED_BACK, $partTrashPath)
                ->log($this->resultHandler, __METHOD__);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $this->mediaInfoHistory->keepReplaced($partId)->log($this->resultHandler, __METHOD__);
        }

        // Step 4 makes the database transition.
        $applied = $this->mediaFileLifecycleRepository->restoreTrashedVersion(
            $version->id,
            DbClock::now(),
            $displaced['media_file_id'] ?? null,
            $displaced['trash_path'] ?? null,
        )->log($this->resultHandler, __METHOD__);

        if ($applied->isFailure()) {
            // The bytes are back and the record still says deleted. The move is not undone,
            // because the file on disk is the user's data and is now in the right place, and a
            // scan re-adopts it. The database half is reported loudly instead.
            return Result::databaseFailure(
                'The file was restored on disk but the library record could not be '
                . 'updated: ' . ReaderMessage::of($applied),
            )->withFailureReason(MessageAudience::Reader)->withCause($applied)->withCategory(LogCategory::forClass(self::class));
        }

        if ($version->edgeHash === null) {
            $this->edgeHashFiller->fill($version->id, $destination, $version->fileSize, $version->fileMtime);
        }
        $sidecarIds = $this->restoredSidecars->renameBack($displaced['path'] ?? $destination, $destination);
        // The NFO files Move to Trash or Delete Title took with the file come back with it.
        $this->restoredNfoFiles->putBackWith($version);
        $subtitles = $this->filesBackWith($version, $displaced['split_subtitles'] ?? [], $trashFolder, $alongside);
        $this->finishRestore($version, $displaced['media_file_id'] ?? null, $sidecarIds, queueCompletion: !$alongside);

        $this->logger->info('Restored file to ' . $destination . ' from ' . LogText::path($source->path) . '.', LogCategory::forClass(self::class));

        return Result::successWithArray([
            'restored_media_file_id'   => $version->id,
            'restored_path'            => $destination,
            'superseded_media_file_id' => $displaced['media_file_id'] ?? null,
            'source_path'              => $source->path,
            'subtitles'                => $subtitles,
        ], 'File restored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts back the files that went to the trash with the video just restored: the ones a split of
     * it sent there, which `$splitSubtitles` names, and the ones a restore of a split's original
     * set aside with it when it is one of the parts. A subtitle file put back with its video
     * brings nothing back of its own.
     *
     * @param list<int> $splitSubtitles
     * @return string What came back and what stays in the trash, for a person.
     */
    private function filesBackWith(MediaFile $version, array $splitSubtitles, TrashFolder $trashFolder, bool $alongside): string
    {
        $said = $this->bringBackNamedAfter($splitSubtitles, $trashFolder, DeleteReason::CONSUMED);
        if ($alongside || $version->deletedReason !== DeleteReason::ROLLED_BACK || !SidecarFiles::isVideo($version->filename)) {
            return $said;
        }
        $setAside = $this->restoredSidecars->setAsideWith($version)->log($this->resultHandler, __METHOD__);
        if ($setAside->isSuccess() && $setAside->getValue() !== []) {
            $said = trim($said . ' ' . $this->bringBackNamedAfter($setAside->getValue(), $trashFolder, DeleteReason::ROLLED_BACK));
        }

        return $said;
    }

    /**
     * Puts back each subtitle file and each other file named after the video that went to the
     * trash with the video just restored, such as its NFO file, its thumbnail, and the pictures of
     * its Jellyfin `.trickplay` folder. For the original of a split these are the files the split
     * sent to the trash, deleted as `$reason` consumed, so the folder holds what it held before
     * the split and each subtitle's New Subtitles row is listed again in the state it had then:
     * checked, ignored, or new. For a part of a split they are the files a restore of the
     * original rolled back with the part. The message names a `.trickplay` folder once, by its
     * name, rather than each picture in it. The row is the subtitle's own, which the split left as
     * it was, and it lists again once its file is live.
     *
     * A file that is live already, because a person put it back, stays as it is, and so does one
     * that left the trash another way since. A file whose name another file has now stays in the
     * trash rather than set that file aside, because nobody asked for that file to go. Each
     * failure leaves the others and the video in place.
     *
     * @param list<int> $subtitleIds The ids of the files, such as the ones the split event lists
     *                               under `subtitles`, which name the other files too.
     * @param string $reason The {@see DeleteReason} the files went to the trash with.
     * @return string What came back and what stays in the trash, for a person, or nothing when
     *                no file beside the video went to the trash with it.
     */
    private function bringBackNamedAfter(array $subtitleIds, TrashFolder $trashFolder, string $reason): string
    {
        $back = [];
        $othersBack = [];
        $left = [];
        foreach ($subtitleIds as $id) {
            $read = $this->mediaFileRepository->findFileById($id)->log($this->resultHandler, __METHOD__);
            $subtitle = $read->isSuccess() ? $read->getValue() : null;
            if ($subtitle === null || $subtitle->deletedAt === null || $subtitle->deletedReason !== $reason) {
                continue;
            }
            $isSubtitle = FileTypeService::getCategory(strtolower(pathinfo($subtitle->filename, PATHINFO_EXTENSION))) === FileTypeService::CATEGORY_SUBTITLE;
            $named = ($isSubtitle ? 'The subtitle file ' : 'The file ') . $subtitle->filename;
            if (file_exists(WindowsLongPath::forPhp($subtitle->filePath))) {
                $left[] = $named . ' stays in the trash, because another file has its name now.';
                continue;
            }
            $restored = $this->restoreVersion($id, $trashFolder, null, true);
            if ($restored->isFailure()) {
                $left[] = $named . ' could not come back from the trash. ' . ReaderMessage::of($restored);
                continue;
            }
            if ($isSubtitle) {
                $back[] = $subtitle->filename;
            } else {
                $othersBack[] = self::trickplayFolderOf($subtitle->filePath) ?? $subtitle->filename;
            }
        }
        $othersBack = array_values(array_unique($othersBack));

        $said = [];
        if ($back !== []) {
            $said[] = CountFormatter::noun(count($back), 'The subtitle file ', 'The subtitle files ') . ListWords::joined($back) . ' came back from the trash with it.';
        }
        if ($othersBack !== []) {
            $said[] = CountFormatter::noun(count($othersBack), 'The file named after it, ', 'The files named after it, ') . ListWords::joined($othersBack) . ', came back from the trash too.';
        }
        $said = [...$said, ...$left];
        if ($left !== []) {
            $this->logger->warning('Restored a video and left files named after it in the trash: ' . implode(' ', $said), LogCategory::forClass(self::class));
        }

        return implode(' ', $said);
    }

    /** The name of the `.trickplay` folder a file lies in, or null for a file in no such folder. */
    private static function trickplayFolderOf(string $path): ?string
    {
        foreach (array_reverse(explode('/', PathNormalizer::toUnix(dirname($path)))) as $folder) {
            if (str_ends_with(strtolower($folder), SidecarFiles::TRICKPLAY)) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * Whether a restore that stopped after its move and before its record change left this
     * version at its path. Its copy is gone from the trash, nothing took its place, no file row
     * lists the path, and the file there has the version's size, time, and edge hash. A
     * restore that had to move a successor aside is left to a person, because the move aside is
     * the successor's to settle. A successor or a row at the path the database did not answer
     * about is a failure, because the restore would otherwise report the copy as gone.
     *
     * @return Result<bool>
     */
    private function wasMovedBackByAStoppedRestore(MediaFile $version, string $destination): Result
    {
        $stamp = FileStamp::ofWithoutEdges($destination);
        if ($stamp === null || $stamp->size !== $version->fileSize || $stamp->mtime !== $version->fileMtime) {
            return self::movedBack(false);
        }
        $successor = $this->liveSuccessorOf($version);
        if ($successor->isFailure()) {
            return $successor;
        }
        $atDestination = $this->mediaFileRepository->findLiveFileByPath($destination);
        if ($atDestination->isFailure()) {
            return $atDestination;
        }
        if ($successor->getValue() !== null || $atDestination->getValue() !== null) {
            return self::movedBack(false);
        }

        return self::movedBack($version->edgeHash === null || $this->edgeHashReader->forFile($destination) === $version->edgeHash);
    }

    /** @return Result<bool> */
    private static function movedBack(bool $movedBack): Result
    {
        return Result::successWithBool($movedBack, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Finishes the record change of a restore whose move a stopped run already made.
     *
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string, subtitles: string}>
     */
    private function finishStoppedRestore(MediaFile $version, string $destination, TrashFolder $trashFolder, bool $alongside): Result
    {
        $applied = $this->mediaFileLifecycleRepository->restoreTrashedVersion($version->id, DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return Result::databaseFailure('The file is back at ' . $destination . ', but the library record could not be updated: ' . ReaderMessage::of($applied))
                ->withFailureReason(MessageAudience::Reader)->withCause($applied)->withCategory(LogCategory::forClass(self::class));
        }
        // The run that stopped had not brought a split's subtitles back yet, because that comes
        // after the record change.
        // Nor had it put back the NFO files a trash move took with the file.
        $this->restoredNfoFiles->putBackWith($version);
        $split = $alongside ? null : $this->mediaFileEventRepository->findSplit($version->id)->log($this->resultHandler, __METHOD__);
        $subtitles = $this->filesBackWith($version, $split !== null && $split->isSuccess() ? $split->getValue()->subtitles : [], $trashFolder, $alongside);
        $this->finishRestore($version, null, queueCompletion: !$alongside);
        $this->logger->info('Finished the restore of ' . $destination . ', which an earlier run moved back before it stopped.', LogCategory::forClass(self::class));

        return Result::successWithArray([
            'restored_media_file_id'   => $version->id,
            'restored_path'            => $destination,
            'superseded_media_file_id' => null,
            'source_path'              => $version->trashedPath ?? '',
            'subtitles'                => $subtitles,
        ], 'File restored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes room for the restore, and reports what was moved out of the way.
     *
     * Two things can be in the way and both go:
     *
     *  1. The successor, the live file that took this version's place. It usually sits at a
     *     different path, because an install renames `a.mkv` to `a [CMv1].mkv`. Clearing only
     *     the destination path would put the original back and leave the replacement beside
     *     it, so the library holds two live copies of the same content with the successor's
     *     row still live. It is found by walking the durable lineage forward rather than by
     *     path.
     *  2. Whatever sits at the destination path. That is normally nothing, because the
     *     original vacated it, and a later scan, a manual copy or an unrelated same-named
     *     file can have claimed it since.
     *
     * A version that a split made into several files has no successor, and its parts stand in
     * its place instead, so each live part goes as a successor would, with the subtitle files of
     * the parts. Without that the folder would hold every episode twice, once in the original and
     * once in its part, and each part's subtitle beside no video. `split_subtitles` names the
     * original's subtitle files the split sent to the trash, which the caller brings back once
     * the original is back.
     *
     * All of them are moved to the trash rather than deleted, because an undo that destroys the thing
     * it undoes is not an undo, and a file the app did not put there is never clobbered.
     *
     * The returned payload names the successor, the row the database transition retires, and
     * separately a tracked squatter, which the caller retires once the restore move succeeds.
     * `$destinationRowId` is the live row at the destination, which the caller read before
     * anything moved, or 0 when no live row lists the path.
     * `moves` records every source and destination, so a later failure can put everything
     * back.
     *
     * @return Result<Displacement>
     */
    private function displaceOccupant(string $destination, MediaFile $version, string $restoreSource, TrashFolder $trashFolder, int $destinationRowId): Result
    {
        /** @var Displacement $displaced */
        $displaced = ['moves' => []];

        $live = $this->liveSuccessorOf($version);
        if ($live->isFailure()) {
            return $live;
        }
        $joined = $live->getValue() === null ? $this->restoredSidecars->joinedFrom($version) : null;
        if ($joined?->isFailure() === true) {
            return $joined;
        }
        $successor = $live->getValue() ?? $joined?->getValue();
        $split = $successor === null ? $this->mediaFileEventRepository->findSplit($version->id) : null;
        if ($split?->isFailure() === true) {
            return $split;
        }
        $splitEvent = $split?->getValue() ?? new SplitEvent();
        $parts = $this->livePartsOf($version, $splitEvent);
        if ($parts->isFailure()) {
            return $parts;
        }
        /** @var list<MediaFile> $splitParts */
        $splitParts = $parts->getValue();
        if ($splitEvent->subtitles !== []) {
            $displaced['split_subtitles'] = $splitEvent->subtitles;
        }
        $refusal = $this->displacementRefusal(array_filter(
            [$successor?->filePath, $destination, ...array_map(static fn(MediaFile $part): string => $part->filePath, $splitParts)],
            static fn(?string $path): bool => $path !== null && is_file(WindowsLongPath::forPhp($path)),
        ));
        if ($refusal !== null) {
            return $refusal;
        }
        $readOnly = $this->readOnlyRefusal($restoreSource, $destination, [
            ...array_map(static fn(MediaFile $part): string => $part->filePath, $splitParts),
            ...($successor === null ? [] : [$successor->filePath]),
            $destination,
        ]);
        if ($readOnly !== null) {
            return $readOnly;
        }
        foreach ($splitParts as $part) {
            $moved = $this->moveAside($part->filePath, $trashFolder);
            if ($moved->isFailure()) {
                $this->undoDisplacement($displaced);
                return $moved;
            }
            $displaced['moves'][$moved->getValue()] = $part->filePath;
            $displaced['split_parts'][$part->id] = $moved->getValue();
        }
        if ($successor !== null) {
            $displaced['media_file_id'] = $successor->id;
            $displaced['path'] = $successor->filePath;
            if (is_file(WindowsLongPath::forPhp($successor->filePath))) {
                $moved = $this->moveAside($successor->filePath, $trashFolder);
                if ($moved->isFailure()) {
                    return $moved;
                }
                $displaced['trash_path'] = $moved->getValue();
                $displaced['moves'][$moved->getValue()] = $successor->filePath;
            }
        }

        // The destination may still be occupied, by the successor when the install did not
        // rename, which shares the path and was already moved above and so is no longer a
        // file, or by something unrelated.
        if (is_file(WindowsLongPath::forPhp($destination))) {
            $moved = $this->moveAside($destination, $trashFolder);
            if ($moved->isFailure()) {
                $this->undoDisplacement($displaced);
                return $moved;
            }
            $squatterPath = $moved->getValue();
            $displaced['moves'][$squatterPath] = $destination;

            if (!isset($displaced['trash_path'])) {
                $displaced['trash_path'] = $squatterPath;
            }

            // A tracked squatter that is not the successor is only noted here, and the
            // caller retires its row once the restore move has succeeded. Retiring it now
            // would break the failure path, because undoDisplacement() puts the file back at
            // $destination and a soft-deleted row pointing at a live file is the state this
            // method exists to avoid.
            $squatterId = $destinationRowId;
            if ($squatterId > 0 && $squatterId !== $version->id && $squatterId !== ($displaced['media_file_id'] ?? 0)) {
                $displaced['squatter_media_file_id'] = $squatterId;
                $displaced['squatter_trash_path'] = $squatterPath;
            }
        }

        return Result::successWithArray($displaced, 'Restore path cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live files a split of this version made, the parts and the subtitle files it cut for
     * them, each followed to the file that took its place since, such as a part a person renamed or
     * a part a media manager replaced at the same name, then the live subtitle files named for the
     * parts, such as one a person added since. A part
     * whose file is gone, or that a later run took away, has nothing to move and is left out, and
     * so is a subtitle of the original itself. A row the database did not answer about is a
     * failure, because the restore would otherwise put the original back beside the parts.
     *
     * @return Result<list<MediaFile>>
     */
    private function livePartsOf(MediaFile $version, SplitEvent $split): Result
    {
        if ($split->parts === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $parts = [];
        foreach ([...$split->parts, ...$split->subtitleParts] as $partId) {
            $read = $this->mediaFileRepository->findFileById($partId);
            if ($read->isFailure()) {
                return $read;
            }
            $part = $read->getValue();
            if ($part !== null && $part->deletedAt !== null) {
                $successor = $this->liveSuccessorOf($part);
                if ($successor->isFailure()) {
                    return $successor;
                }
                // A part replaced outside Tabularr, as a media manager replaces an episode with a
                // better release, has no event to its successor, only the new row of its path.
                if ($successor->getValue() === null && $part->deletedReason === DeleteReason::CHANGED) {
                    $successor = $this->newestRowAtPathOf($part, $version->id);
                    if ($successor->isFailure()) {
                        return $successor;
                    }
                    $newest = $successor->getValue();
                    if ($newest !== null && $newest->deletedAt !== null) {
                        $successor = $this->liveSuccessorOf($newest);
                        if ($successor->isFailure()) {
                            return $successor;
                        }
                    }
                }
                $part = $successor->getValue();
            }
            if ($part !== null && $part->id !== $version->id && !isset($parts[$part->id]) && is_file(WindowsLongPath::forPhp($part->filePath))) {
                $parts[$part->id] = $part;
            }
        }
        $named = $this->restoredSidecars->sidecarsNamedFor(array_values($parts), $version->filename);
        if ($named->isFailure()) {
            return $named;
        }
        foreach ($named->getValue() as $sidecar) {
            $parts[$sidecar->id] ??= $sidecar;
        }
        foreach ($split->subtitles as $originalSubtitleId) {
            unset($parts[$originalSubtitleId]);
        }

        return Result::successWithArray(array_values($parts), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure naming the safety policy that protects one of the files this restore would
     * move to the trash, or the task whose output waits in Staged Files for one of them, or null.
     *
     * @param array<int, string|null> $paths
     * @return Result<never>|null
     */
    private function displacementRefusal(array $paths): ?Result
    {
        foreach ($paths as $path) {
            $waiting = $this->waitingOutputs->refusalFor((string) $path);
            if ($waiting !== null) {
                return Result::invalidArgumentFailure($waiting, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            $protection = $this->titleTagPolicies->protectionFromReplacement((string) $path)->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return Result::databaseFailure('This file cannot be restored: the safety policies could not be read.')->withFailureReason(MessageAudience::Reader)->withCause($protection);
            }
            $named = $protection->getValue();
            if ($named !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    'This file cannot be restored: the safety policy "%s" protects the file it would replace.',
                    LogText::name($named->policyName),
                ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * The failure for a file of this restore with the read-only attribute that would move to
     * another drive on Windows, asked of the copy that comes back and of every file it sets
     * aside before any of them moves, or null.
     *
     * Windows does not delete such a file after its copy, so the restore would otherwise copy
     * the live file to the trash, fail on the next file, and copy the live file back. A file
     * that is not there, or whose trash folder is not known, is left to the move itself.
     *
     * @param list<string> $aside the files the restore would set aside
     * @return Result<never>|null
     */
    private function readOnlyRefusal(string $restoreSource, string $destination, array $aside): ?Result
    {
        $options = new TransferOptions(preserveMtime: true, label: 'restore');
        $back = $this->fileTransfer->readOnlyGroupRefusal([[$restoreSource, $destination]], $options);
        if ($back !== null) {
            return Result::fileSystemFailure('Could not move the original back into place: ' . TransferFailure::readerText($back))
                ->withCause($back)->withCategory(LogCategory::forClass(self::class));
        }
        foreach (array_unique($aside) as $path) {
            if (!is_file(WindowsLongPath::forPhp($path))) {
                continue;
            }
            // The folder that decides the trash is on the drive the file is set aside to.
            $trashFolder = $this->trashPathProvider->decidingFolder($path);
            if ($trashFolder === '') {
                continue;
            }
            $refused = $this->fileTransfer->readOnlyGroupRefusal(
                [[$path, PathNormalizer::join($trashFolder, basename($path))]],
                new TransferOptions(preserveMtime: true, label: 'displace'),
            );
            if ($refused !== null) {
                return Result::fileSystemFailure('Could not move ' . LogText::path($path) . ' out of the way: ' . TransferFailure::readerText($refused))
                    ->withCause($refused)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * The live file standing in this version's place, or null.
     *
     * It walks `media_file_events` forward one replacement hop at a time until it reaches a
     * row that is still live. That log is durable and outlives the per-run task history.
     * Restoring v1 while v3 is live therefore displaces v3 rather than v2, which is what
     * restoring an old node of the timeline means.
     *
     * The hop budget guards against a cycle. The log is append-only and does not loop, an
     * infinite walk here would hang a request, and no real lineage is that long.
     *
     * A row the database did not answer about is a failure, because reading it as no successor
     * would put the version back over a live file without moving that file aside.
     *
     * @return Result<MediaFile|null>
     */
    public function liveSuccessorOf(MediaFile $version): Result
    {
        $currentId = $version->id;

        for ($hop = 0; $hop < self::MAX_LINEAGE_HOPS; $hop++) {
            $replacement = $this->mediaFileEventRepository->findForwardReplacement($currentId);
            if ($replacement->isFailure()) {
                return $replacement;
            }
            $nextId = $replacement->getValue();
            if ($nextId === null || $nextId === $version->id) {
                return self::successor(null);
            }

            $nextRead = $this->mediaFileRepository->findFileById($nextId);
            if ($nextRead->isFailure()) {
                return $nextRead;
            }
            $next = $nextRead->getValue();
            if ($next === null) {
                return self::successor(null);
            }
            if ($next->deletedAt === null) {
                return self::successor($next);
            }
            if ($next->deletedReason === DeleteReason::CHANGED) {
                $newestRead = $this->newestRowAtPathOf($next, $version->id);
                if ($newestRead->isFailure()) {
                    return $newestRead;
                }
                $newest = $newestRead->getValue();
                if ($newest === null || $newest->deletedAt === null) {
                    return self::successor($newest);
                }
                $nextId = $newest->id;
            }

            $currentId = $nextId;
        }

        $this->logger->warning(sprintf(
            'Gave up walking the lineage of media_file_id=%d after %s hops.',
            $version->id,
            CountFormatter::format(self::MAX_LINEAGE_HOPS),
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
    private function newestRowAtPathOf(MediaFile $changed, int $versionId): Result
    {
        $identity = $this->mediaFileRepository->findMediaFileIdentityByPath($changed->filePath);
        if ($identity->isFailure()) {
            return $identity;
        }
        $newestRead = $this->mediaFileRepository->findFileById($identity->getValue()['id'] ?? 0);
        if ($newestRead->isFailure()) {
            return $newestRead;
        }
        $newest = $newestRead->getValue();

        return self::successor($newest === null || $newest->id === $changed->id || $newest->id === $versionId ? null : $newest);
    }

    /** @return Result<MediaFile|null> */
    private static function successor(?MediaFile $file): Result
    {
        return Result::successWithNullableObject($file, MediaFile::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a restored file the time its row records, when it holds the bytes the row records.
     *
     * An install dates the copy it trashes to that moment, so without this the next scan would
     * read a restored original as a changed file and give it a new row.
     */
    private function takeRecordedTime(string $path, MediaFile $version): void
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        if ($version->fileMtime < 1 || $version->edgeHash === null || is_link($phpPath)
            || @filesize($phpPath) !== $version->fileSize || @filemtime($phpPath) === $version->fileMtime
            || $this->edgeHashReader->forFile($path) !== $version->edgeHash) {
            return;
        }
        if (!$this->fileTransfer->setModifiedTime($path, $version->fileMtime)) {
            $this->logger->verbose('Could not give the restored file its time back: ' . LogText::path($path), LogCategory::forClass(self::class));
        }
    }

    /**
     * Moves one file into the restoring task's folder of the trash, returning its new path.
     *
     * @return Result<string>
     */
    private function moveAside(string $path, TrashFolder $trashFolder): Result
    {
        // The file is set aside for the restored copy, and goes back if the copy never takes its name.
        $setAside = new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $path, takenBy: $path);
        $trashPathResult = $this->trashPathProvider->getTrashFile($path, $trashFolder, $setAside)->log($this->resultHandler, __METHOD__);
        if ($trashPathResult->isFailure()) {
            return Result::fileSystemFailure(
                'Could not move ' . LogText::path($path) . ' out of the way: ' . ReaderMessage::of($trashPathResult),
            )->withCause($trashPathResult)->withCategory(LogCategory::forClass(self::class));
        }
        $trashPath = $trashPathResult->getValue();
        $moveResult = $this->fileTransfer->move($path, $trashPath, new TransferOptions(preserveMtime: true, label: 'displace'))
            ->log($this->resultHandler, __METHOD__);
        if ($moveResult->isFailure()) {
            return Result::fileSystemFailure(
                'Could not move ' . LogText::path($path) . ' out of the way: ' . TransferFailure::readerText($moveResult),
            )->withCause($moveResult)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->info('Displaced to trash: ' . LogText::path($trashPath), LogCategory::forClass(self::class));

        return Result::successWithString($trashPath);
    }

    /**
     * Puts every displaced file back where it came from after a failed restore move, so a
     * half-completed restore never leaves a library path empty.
     *
     * Each move is undone independently and a failure is loud rather than fatal. The files are
     * all still in the trash tree, so nothing is lost, and the log names where they ended up,
     * because only a person can finish the job from there.
     *
     * This path touches no database row. When a restore move fails, neither the successor nor
     * a tracked squatter has had its row modified, because the successor is retired inside the
     * step-4 transaction and the squatter right after the move succeeds, so putting the bytes
     * back leaves rows and files agreeing.
     *
     * @param Displacement $displaced
     */
    private function undoDisplacement(array $displaced): void
    {
        foreach ($displaced['moves'] as $trashPath => $originalPath) {
            if (!is_file(WindowsLongPath::forPhp($trashPath))) {
                continue;
            }

            // preserveMtime for the reason step 3 does, because this rollback puts a file
            // back where it was and leaves the library as it was before the attempt.
            $returned = $this->fileTransfer
                ->move($trashPath, $originalPath, new TransferOptions(preserveMtime: true, label: 'undo-displace'))
                ->log($this->resultHandler, __METHOD__);
            if ($returned->isFailure()) {
                $this->logger->error(sprintf(
                    'Restore failed and a displaced file could not be put back: '
                    . 'it is at %s and %s is now empty.',
                    LogText::path($trashPath),
                    LogText::path($originalPath),
                ), LogCategory::forClass(self::class));
                continue;
            }

            $this->logger->info('Restore aborted; displaced file returned to ' . LogText::path($originalPath), LogCategory::forClass(self::class));
        }
    }

    /**
     * The post-restore bookkeeping: snapshots the retired successor's MediaInfo and drops its
     * regenerable data, refreshes mediainfo for the row that is live again, records the durable
     * history event, checks the subtitles that were checked on it again, and queues the completion that tells Sonarr, Radarr, Lidarr and the media
     * servers the file is back.
     *
     * Each is best-effort, because the restore has committed and none of them failing is
     * a reason to tell the user it did not happen. The completion is a queued task rather than
     * a call here, so the restore answers without waiting on the scan request gap between
     * requests to one server.
     *
     * @param list<int> $sidecarIds The sidecars renamed back with the version.
     * @param bool $factsCarried Whether the version's row holds the successor's release facts.
     * @param bool $queueCompletion Whether to queue the completion, which a subtitle put back
     *                              with its video leaves to the video's.
     */
    public function finishRestore(MediaFile $version, ?int $supersededId, array $sidecarIds = [], bool $factsCarried = true, bool $queueCompletion = true): void
    {
        // The retired successor keeps its MediaInfo for a compare, and the restored version,
        // live again, reads its own stored MediaInfo rather than its old snapshot.
        if ($supersededId !== null && $supersededId > 0) {
            $this->mediaInfoHistory->keepReplaced($supersededId)->log($this->resultHandler, __METHOD__);
            $this->regenerableCleaner->purgeReplaced($supersededId, $factsCarried)->log($this->resultHandler, __METHOD__);
        }
        $this->mediaInfoHistory->forgetLive($version->id)->log($this->resultHandler, __METHOD__);
        $this->subtitleChecks?->videoCameBack($version->id)->log($this->resultHandler, __METHOD__);

        try {
            $this->mediainfoService->populateForMediaFileIds([$version->id, ...$sidecarIds]);
        } catch (\Throwable $e) {
            $this->logger->warning('MediaInfo refresh after restore failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }

        // The event's direction mirrors every other lineage edge in the table, where
        // media_file_id is the version being superseded and new_media_file_id the one that
        // takes over. A restore with a successor therefore points from the successor to the
        // restored row, which also keeps both rows in the same connected component when the
        // file-history modal walks lineage edges. A plain un-trash has no successor, so the
        // restored row is its own subject.
        $subjectId = ($supersededId !== null && $supersededId > 0) ? $supersededId : $version->id;
        $producedId = ($supersededId !== null && $supersededId > 0) ? $version->id : null;

        $this->mediaFileEventRepository
            ->record($subjectId, $producedId, null, null, self::EVENT_RESTORED, null)
            ->log($this->resultHandler, __METHOD__);

        if ($queueCompletion) {
            $this->completionQueue->queue($version->id, $version->filePath)->log($this->resultHandler, __METHOD__);
        }
    }
}
