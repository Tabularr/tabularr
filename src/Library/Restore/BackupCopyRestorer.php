<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferFailure;
use App\Core\Files\TransferOptions;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashCopyTrack;
use App\Library\Files\TrashRecordHint;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Puts a backup copy back from the trash, for Settings, Trash, as {@see FileRestoreService} does
 * for a version with a `media_files` row of its own.
 *
 * A copy with an `original_path` goes back there. A subtitle track a task took out of a container
 * never had a path, so it becomes a sidecar beside its video, named as Extract Subtitles names
 * one, or from the copy's own name when the copy recorded no track. A fixed audio track has no
 * place to go, and its refusal points to the file's original copy. A copy whose file a purge
 * removed offers nothing, because the app no longer tracks that title.
 *
 * Whatever already stands at the path moves to the trash and is recorded as a `replaced` copy of
 * its own, so a restore never overwrites a file and can itself be undone. The caller queues the
 * scan that updates the index, because a queued task belongs above this layer.
 */
class BackupCopyRestorer
{
    /** The marker a variant copy carries, and the counter that keeps its name unique. */
    private const string VARIANT_MARKER = '/\.(?:ORIGINAL|CLEANED|CONVERTED|FIXED)(?:_\d+)?(?=\.[^.]+$)/';

    /** Why a copy the app knows no library file of cannot be restored. */
    public const string NO_FILE = 'Tabularr knows no library file this copy was, so it has nowhere to go back to. Delete it, or let retention remove it.';

    /**
     * Why a copy cannot be restored while the database does not answer about its file, which is
     * not a file the library lost, so the copy stays in the trash.
     */
    public const string DATABASE_SILENT = 'The database did not answer, so Tabularr cannot tell where this copy goes back to. Nothing was changed.';

    public function __construct(
        private readonly TrashCopyRepository $copies,
        private readonly MediaFileRepository $mediaFiles,
        private readonly FileRestoreService $versions,
        private readonly TrashLocations $locations,
        private readonly TrashPathProvider $trashPaths,
        private readonly ExtractedSubtitlePathPlanner $subtitlePaths,
        private readonly FileTransfer $fileTransfer,
        private readonly WritePolicy $writePolicy,
        private readonly TitleTagPolicyService $titleTagPolicies,
        private readonly DirectoryTools $directoryTools,
        private readonly RunOptions $runOptions,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Where this copy would go, or why it cannot, from its record alone. Settings, Trash asks
     * this for each rendered row and before it queues a restore, because a web request must not
     * open a path on a share that may be silent. A subtitle track with no path of its own reads
     * its video's path, and the task names the sidecar when it runs {@see check()}.
     */
    public function checkRecord(TrashCopy $copy): BackupCopyRestoreCheck
    {
        if ($copy->mediaFileId < 1) {
            return BackupCopyRestoreCheck::refused(self::NO_FILE);
        }
        $read = $this->mediaFiles->findFileById($copy->mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return BackupCopyRestoreCheck::refused(self::DATABASE_SILENT);
        }
        $file = $read->getValue();
        if ($file === null) {
            return BackupCopyRestoreCheck::refused('Tabularr no longer tracks this file, because its library data was purged, so it has no version to restore to.');
        }
        if ($copy->role === TrashCopyRole::FIXED_AUDIO) {
            return BackupCopyRestoreCheck::refused($this->fixedAudioReason($copy));
        }
        if ($copy->originalPath === null && !TrashCopyRole::isSubtitle($copy->role)) {
            return BackupCopyRestoreCheck::refused('This copy never had a place in the library, so it has nowhere to go back to.');
        }
        $destination = $copy->originalPath ?? $copy->sourcePath;
        $overlong = LongNamePolicy::exactNameRefusal($destination);
        if ($overlong !== '') {
            return BackupCopyRestoreCheck::refused('This copy cannot be restored. ' . $overlong);
        }

        return BackupCopyRestoreCheck::to($destination);
    }

    /**
     * Where this copy would go, or why it cannot, with the disk asked too. The task asks before
     * it moves anything.
     */
    public function check(TrashCopy $copy): BackupCopyRestoreCheck
    {
        if ($copy->mediaFileId < 1) {
            return BackupCopyRestoreCheck::refused(self::NO_FILE);
        }
        $read = $this->mediaFiles->findFileById($copy->mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return BackupCopyRestoreCheck::refused(self::DATABASE_SILENT);
        }
        $file = $read->getValue();
        if ($file === null) {
            return BackupCopyRestoreCheck::refused('Tabularr no longer tracks this file, because its library data was purged, so it has no version to restore to.');
        }
        if ($copy->role === TrashCopyRole::FIXED_AUDIO) {
            return BackupCopyRestoreCheck::refused($this->fixedAudioReason($copy));
        }

        $destination = $copy->originalPath;
        if ($destination === null) {
            if (!TrashCopyRole::isSubtitle($copy->role)) {
                return BackupCopyRestoreCheck::refused('This copy never had a place in the library, so it has nowhere to go back to.');
            }
            // The run records the file it started from, and installing its result ends that row,
            // so the video is usually the version that replaced it.
            $successor = $file->deletedAt === null ? null : $this->versions->liveSuccessorOf($file)->log($this->resultHandler, __METHOD__);
            if ($successor?->isFailure() === true) {
                return BackupCopyRestoreCheck::refused(self::DATABASE_SILENT);
            }
            $video = $successor === null ? $file : $successor->getValue();
            if ($video === null || !is_file(WindowsLongPath::forPhp($video->filePath))) {
                return BackupCopyRestoreCheck::refused('The video this track came from is no longer at ' . $file->filePath . ', so the track has nowhere to go.');
            }
            $named = $this->sidecarPath($copy, $video->filePath);
            if ($named->isFailure()) {
                return BackupCopyRestoreCheck::refused(ReaderMessage::of($named));
            }
            $destination = $named->getValue();
        }

        $overlong = LongNamePolicy::exactNameRefusal($destination);
        if ($overlong !== '') {
            return BackupCopyRestoreCheck::refused('This copy cannot be restored. ' . $overlong);
        }
        $verdict = $this->writePolicy->verdictFor($destination);
        if ($verdict->isRefused()) {
            return BackupCopyRestoreCheck::refused('This copy cannot be restored: ' . $verdict->message);
        }
        if ($copy->libraryRoot !== null && !is_dir(WindowsLongPath::forPhp($copy->libraryRoot))) {
            return BackupCopyRestoreCheck::refused('The library at ' . $copy->libraryRoot . ' is not reachable.');
        }
        if (is_file(WindowsLongPath::forPhp($destination))) {
            $protection = $this->titleTagPolicies->protectionFromReplacement($destination)->log($this->resultHandler, __METHOD__);
            if ($protection->isFailure()) {
                return BackupCopyRestoreCheck::refused('This copy cannot be restored: the safety policies could not be read.');
            }
            $named = $protection->getValue();
            if ($named !== null) {
                return BackupCopyRestoreCheck::refused(sprintf('This copy cannot be restored: the safety policy "%s" protects the file it would replace.', $named->policyName));
            }
        }
        if ($this->locations->resolveEntry($copy->trashPath) === null) {
            return BackupCopyRestoreCheck::refused('The copy is no longer in the trash.');
        }

        return BackupCopyRestoreCheck::to($destination);
    }

    /**
     * Moves the copy to its destination and deletes its row. A file already there goes to the
     * trash first, and returns if the move fails.
     *
     * @param int $jobId The run making the restore, which a displaced file's record names.
     * @param string $taskKey That run's task.
     * @param TrashFolder $trashFolder That task's folder of the trash, which takes the file the copy
     *     replaces.
     * @return Result<array{restored_path: string, displaced_path: string|null}>
     */
    public function restore(TrashCopy $copy, int $jobId, string $taskKey, TrashFolder $trashFolder): Result
    {
        $check = $this->check($copy);
        if ($check->destination === null) {
            return Result::invalidArgumentFailure($check->refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $destination = $check->destination;
        $source = $this->locations->resolveEntry($copy->trashPath);
        if ($source !== null && !$this->runOptions->isDryRun()) {
            $this->fileTransfer->forgetFormerName($source, $destination);
            $source = $this->locations->resolveEntry($copy->trashPath);
        }
        if ($source === null) {
            return Result::fileNotFoundFailure('The copy is no longer in the trash.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('The copy would be restored to ' . $destination . '.');
        }

        $folder = $this->fileTransfer->createDirectory(dirname($destination))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return Result::fileSystemFailure('Could not create the folder to restore into: ' . LogText::path(dirname($destination)))
                ->withCause($folder)->withCategory(LogCategory::forClass(self::class));
        }

        // Windows does not delete a file with the read-only attribute after its copy to another
        // drive, so the copy and the file it sets aside are both asked before either moves.
        $readOnly = $this->readOnlyRefusal($source, $destination);
        if ($readOnly !== null) {
            $this->fileTransfer->removeCreatedFolders($folder->getValue());

            return $readOnly;
        }

        $displaced = null;
        if (is_file(WindowsLongPath::forPhp($destination))) {
            $aside = $this->trashPaths->getTrashFile($destination, $trashFolder, new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $destination, takenBy: $destination))
                ->log($this->resultHandler, __METHOD__);
            if ($aside->isFailure()) {
                return Result::fileSystemFailure('Could not move ' . $destination . ' out of the way: ' . ReaderMessage::of($aside))->withCause($aside)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $moved = $this->fileTransfer->move($destination, $aside->getValue(), new TransferOptions(preserveMtime: true, label: 'displace'))
                ->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                return Result::fileSystemFailure('Could not move ' . $destination . ' out of the way: ' . TransferFailure::readerText($moved))->withCause($moved)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $displaced = $aside->getValue();
        }

        // preserveMtime, because a restore relocates a file rather than producing a new one.
        $restored = $this->fileTransfer->move($source, $destination, new TransferOptions(preserveMtime: true, label: 'restore'))
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            // A displaced file that cannot go back stays in the trash, so it is recorded there.
            if ($displaced !== null && $this->fileTransfer->move($displaced, $destination, new TransferOptions(preserveMtime: true, label: 'undo-displace'))
                ->log($this->resultHandler, __METHOD__)->isFailure()) {
                $this->recordDisplaced($copy, $jobId, $taskKey, $displaced, $destination)->log($this->resultHandler, __METHOD__);
            }

            return Result::fileSystemFailure('Could not move the copy back into place: ' . TransferFailure::readerText($restored))->withCause($restored)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($displaced !== null) {
            $recorded = $this->recordDisplaced($copy, $jobId, $taskKey, $displaced, $destination)->log($this->resultHandler, __METHOD__);
            if ($recorded->isFailure()) {
                return $recorded;
            }
        }

        $deleted = $this->copies->delete([$copy->id])->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $deleted;
        }

        $root = $this->locations->rootOf($source);
        if ($root !== null) {
            $this->directoryTools->pruneEmptyParents($source, $root);
        }
        $this->logger->info('Restored a backup copy to ' . $destination . ' from ' . $source . '.', LogCategory::forClass(self::class));

        return Result::successWithArray(['restored_path' => $destination, 'displaced_path' => $displaced], 'Backup copy restored.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure for the copy, or for the file at its destination, when it has the read-only
     * attribute and would move to another drive on Windows, or null.
     *
     * @return Result<never>|null
     */
    private function readOnlyRefusal(string $source, string $destination): ?Result
    {
        $back = $this->fileTransfer->readOnlyGroupRefusal([[$source, $destination]], new TransferOptions(preserveMtime: true, label: 'restore'));
        if ($back !== null) {
            return Result::fileSystemFailure('Could not move the copy back into place: ' . TransferFailure::readerText($back))->withCause($back)
                ->withCategory(LogCategory::forClass(self::class));
        }
        // The folder that decides the trash is on the drive the file is set aside to.
        $trashFolder = $this->trashPaths->decidingFolder($destination);
        $aside = $trashFolder === '' ? null : $this->fileTransfer->readOnlyGroupRefusal(
            [[$destination, PathNormalizer::join($trashFolder, basename($destination))]],
            new TransferOptions(preserveMtime: true, label: 'displace'),
        );

        return $aside === null ? null : Result::fileSystemFailure('Could not move ' . $destination . ' out of the way: ' . TransferFailure::readerText($aside))
            ->withCause($aside)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records the file a restore moved out of the way as a `replaced` copy of its own.
     *
     * @return Result<int>
     */
    private function recordDisplaced(TrashCopy $copy, int $jobId, string $taskKey, string $displaced, string $destination): Result
    {
        return $this->copies->record($copy->mediaFileId, $jobId, $taskKey, $copy->sourcePath, [[
            'role'          => TrashCopyRole::REPLACED,
            'filename'      => $displaced,
            'original_path' => $destination,
        ]], DbClock::now());
    }

    /**
     * The sidecar a track becomes beside its video. A recorded track is named as Extract Subtitles
     * names it, keeping the format it was saved in. A copy that recorded none is named from its
     * own name with the variant marker removed.
     *
     * @return Result<string>
     */
    private function sidecarPath(TrashCopy $copy, string $videoPath): Result
    {
        $track = TrashCopyTrack::fromJson($copy->trackJson);
        if ($track === null) {
            $name = (string) preg_replace(self::VARIANT_MARKER, '', $copy->name());

            return Result::successWithString(PathNormalizer::join(dirname($videoPath), $name));
        }

        $subtitle = new SubtitleTrack();
        $subtitle->setId($copy->track ?? 0);
        $subtitle->setLanguage($track->language);
        $subtitle->setExtension(strtolower(FileExtension::of($copy->trashPath)) ?: $track->format);
        $subtitle->setForced($track->forced);
        $subtitle->setHearingImpaired($track->sdh);

        $planned = $this->subtitlePaths->plan($videoPath, new SubtitleTrackCollection([$subtitle]), false, true, true, true, false)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        return Result::successWithString($planned->getValue()[0] ?? '');
    }

    /** The grayed-out Restore's reason: the fix is undone by the file's original copy. */
    private function fixedAudioReason(TrashCopy $copy): string
    {
        $found = $this->copies->supersededCopyOf($copy->mediaFileId)->log($this->resultHandler, __METHOD__);
        $path = $found->isFailure() ? '' : $found->getValue();

        return $path === ''
            ? 'The original copy of this file is no longer in the trash, so the audio fix cannot be undone from here.'
            : 'To undo the audio fix, restore ' . TrashDirectoryNames::withoutSuffix(basename($path)) . ', the original copy of this file.';
    }
}
