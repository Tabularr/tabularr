<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Config\Cli\RunOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Restore\FileRestoreService;
use App\Library\Scanner\EdgeHashReader;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRunEffect;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;

/**
 * Undoes an in-place track edit by writing the old titles, languages and flags back with
 * mkvpropedit, since such an edit keeps no copy of the file.
 *
 * The write changes the file at its own path, so it inserts a new `media_files` row and retires
 * the edit's row, as any change at a path does. The file keeps its current name, so its sidecars
 * and the media managers' paths stay right. A record is spent once written back, because the
 * version it describes then has a successor of its own.
 */
class TrackPropertyReverter
{
    public function __construct(
        private readonly TrackRevertRepository          $trackReverts,
        private readonly MediaFileRepository            $mediaFileRepository,
        private readonly MediaFileLifecycleRepository   $mediaFileLifecycleRepository,
        private readonly MediaManagerSatelliteRepository $mediaManagerSatelliteRepository,
        private readonly MediaFileReleaseRepository     $mediaFileReleaseRepository,
        private readonly FileRestoreService             $fileRestoreService,
        private readonly MkvPropEditProcessor           $mkvPropEditProcessor,
        private readonly TrackPropertyRecorder          $recorder,
        private readonly EdgeHashReader                 $edgeHashReader,
        private readonly WritePolicy                    $writePolicy,
        private readonly TitleTagPolicyService          $titleTagPolicies,
        private readonly RunOptions                     $runOptions,
        private readonly ResultHandler                  $resultHandler,
        private readonly LoggerInterface                $logger,
    ) {}

    /** Whether this version has a record, and whether the file still allows writing it back. */
    public function check(int $versionId): TrackRevertCheck
    {
        $found = $this->trackReverts->find($versionId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure() || $found->getValue() === null) {
            return TrackRevertCheck::none();
        }
        /** @var array{output_media_file_id: int, revert_json: string} $row */
        $row = $found->getValue();

        $revert = TrackPropertyRevert::fromJson($row['revert_json'], $problem);
        if ($revert === null) {
            $this->logger->warning(StoredJsonProblem::row('task_track_reverts', 'revert_json', $versionId, $problem ?? '', 'no track properties to write back'), LogCategory::forClass(self::class));
            return TrackRevertCheck::none();
        }

        $read = $this->mediaFileRepository->findFileById($row['output_media_file_id'])->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return TrackRevertCheck::refused('The database did not answer, so Tabularr cannot tell whether the file this edit made is still there. Nothing was changed.');
        }
        $output = $read->getValue();
        if ($output === null || $output->deletedAt !== null) {
            return TrackRevertCheck::refused('A later version replaced the file this edit made, so its track properties cannot be written back.');
        }
        $verdict = $this->writePolicy->verdictFor($output->filePath);
        if ($verdict->isRefused()) {
            return TrackRevertCheck::refused($verdict->message);
        }
        $protection = $this->titleTagPolicies
            ->protectionOf($output->filePath, new TitleTagRunEffect(changesFiles: true, dryRun: $this->runOptions->isDryRun()))
            ->log($this->resultHandler, __METHOD__);
        if ($protection->isFailure()) {
            return TrackRevertCheck::refused('The safety policies could not be read.');
        }
        $named = $protection->getValue();
        if ($named !== null) {
            return TrackRevertCheck::refused(sprintf('The safety policy "%s" protects the file, so its track properties cannot be written back.', $named->policyName));
        }
        $stat = $this->recorder->fileStat($output->filePath);
        if ($stat === null || $stat['size'] !== $revert->fileSize || $stat['mtime'] !== $revert->fileMtime) {
            return TrackRevertCheck::refused('The file has changed since this edit, so its track properties cannot be written back.');
        }

        return TrackRevertCheck::ready($revert, $output, $versionId);
    }

    /**
     * Writes the record back and makes the result the live version. A failure before the write
     * leaves the file and its rows as they were.
     *
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string}>
     */
    public function revert(TrackRevertCheck $check): Result
    {
        if ($check->revert === null || $check->output === null) {
            return Result::invalidArgumentFailure($check->refusal ?? 'This version has no track properties to write back.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $revert = $check->revert;
        $output = $check->output;
        $path = $output->filePath;

        // The size and date cannot see a property another program rewrote and dated back.
        $current = $this->recorder->read($path, $revert->keys());
        if ($current->isFailure()) {
            return $current;
        }
        /** @var array<array-key, array<string, bool|string|null>> $snapshot */
        $snapshot = $current->getValue();
        if (!self::holds($revert, $snapshot, 'after')) {
            return Result::invalidArgumentFailure('The file has changed since this edit, so its track properties cannot be written back.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('The track properties of ' . LogText::path($path) . ' would be written back.');
        }

        $written = $this->writeBack($revert, $path);
        if ($written->isFailure()) {
            return $written;
        }

        return $this->replaceRow($check->versionId, $output->id, $path);
    }

    /** @return Result<null> */
    private function writeBack(TrackPropertyRevert $revert, string $path): Result
    {
        // The processor is a container singleton that a long-lived worker hands to the next
        // task, so its three settings go back to what that task set, whatever the write does.
        $processor = $this->mkvPropEditProcessor;
        $saved = [$processor->isDryRun(), $processor->isIgnoreErrors(), $processor->isFinalize()];
        $processor->clearTrackArguments();
        $processor->setIsDryRun(false);
        $processor->setIsIgnoreErrors(false);
        $processor->setFinalize(false);
        try {
            foreach ($revert->tracks as $track) {
                foreach ($track['changes'] as $field => $change) {
                    $this->queue($track['uid'], $field, $change['before']);
                }
            }
            $applied = $processor->applyTrackProperties(new TaskRunFile($path))->log($this->resultHandler, __METHOD__);
        } finally {
            $processor->setIsDryRun($saved[0]);
            $processor->setIsIgnoreErrors($saved[1]);
            $processor->setFinalize($saved[2]);
        }
        if ($applied->isFailureOrNoOp()) {
            return Result::commandFailure('Could not write the track properties back: ' . $applied->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $read = $this->recorder->read($path, $revert->keys());
        if ($read->isFailure()) {
            return $read;
        }
        /** @var array<array-key, array<string, bool|string|null>> $snapshot */
        $snapshot = $read->getValue();
        if (!self::holds($revert, $snapshot, 'before')) {
            return Result::commandFailure('The file does not read back with its earlier track properties: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    private function queue(string $uid, string $field, bool|string|null $value): void
    {
        $processor = $this->mkvPropEditProcessor;
        if ($uid === TrackPropertyRevert::SEGMENT) {
            // An empty title deletes the element, which is how a file with none reads back.
            $field === 'title'
                ? $processor->setContainerTitle(is_string($value) ? $value : '')
                : $this->logger->warning('A stored track revert names an unknown segment property: ' . $field, LogCategory::forClass(self::class));
            return;
        }
        match ($field) {
            'title'            => is_string($value) ? $processor->setTrackTitle($uid, $value) : $processor->deleteTrackTitle($uid),
            'language'         => $processor->setTrackLanguage($uid, is_string($value) ? $value : 'und'),
            'language_ietf'    => is_string($value) ? $processor->setTrackLanguageIetf($uid, $value) : $processor->deleteTrackLanguageIetf($uid),
            'default'          => $processor->setTrackDefault($uid, $value === true),
            'forced'           => $processor->setTrackForced($uid, $value === true),
            'enabled'          => $processor->setTrackEnabled($uid, $value === true),
            'hearing_impaired' => $processor->setTrackHearingImpaired($uid, $value === true),
            'visual_impaired'  => $processor->setTrackVisualImpaired($uid, $value === true),
            'commentary'       => $processor->setTrackCommentary($uid, $value === true),
            'original'         => $processor->setTrackOriginal($uid, $value === true),
            default            => $this->logger->warning('A stored track revert names an unknown property: ' . $field, LogCategory::forClass(self::class)),
        };
    }

    /**
     * Whether every property the record names holds its value from one side of the edit.
     *
     * @param array<array-key, array<string, bool|string|null>> $snapshot
     * @param 'before'|'after' $side
     */
    private static function holds(TrackPropertyRevert $revert, array $snapshot, string $side): bool
    {
        foreach ($revert->tracks as $track) {
            foreach ($track['changes'] as $field => $change) {
                if (($snapshot[$track['uid']][$field] ?? null) !== $change[$side]) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The database half: the edit's row is retired as rolled back and a new row holds the file as
     * it now stands. The bytes are already written, so a failure here is reported and a scan
     * adopts the file.
     *
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string}>
     */
    private function replaceRow(int $versionId, int $outputId, string $path): Result
    {
        $now = DbClock::now();
        $replaced = $this->mediaFileLifecycleRepository->replaceProcessedFile($path, $path, DeleteReason::ROLLED_BACK, $now, $this->edgeHashReader->forFile($path), $outputId);
        if ($replaced === null || ($replaced['ok'] ?? true) !== true) {
            return Result::databaseFailure('The track properties were written back but the library record could not be updated: ' . LogText::path($path))->withFailureReason(MessageAudience::Reader)
                ->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array{old_media_file_id: int, new_media_file_id: int} $replaced */
        $newId = $replaced['new_media_file_id'];

        $this->mediaManagerSatelliteRepository->carryOverFile($outputId, $newId, $now)->log($this->resultHandler, __METHOD__);
        $carried = $this->mediaFileReleaseRepository->carryOverAndMerge($outputId, $newId, basename($path), basename($path), $now)->log($this->resultHandler, __METHOD__);
        $this->trackReverts->delete($versionId)->log($this->resultHandler, __METHOD__);

        $restoredRead = $this->mediaFileRepository->findFileById($newId);
        if ($restoredRead->isFailure()) {
            return Result::databaseFailure('The track properties were written back, but the database did not answer about the library record of ' . LogText::path($path) . ', so a scan adopts the file.')
                ->withFailureReason(MessageAudience::Reader)->withCause($restoredRead)->withCategory(LogCategory::forClass(self::class));
        }
        $restored = $restoredRead->getValue();
        if ($restored === null) {
            return Result::databaseFailure('The library lost the row it just wrote for ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        $this->fileRestoreService->finishRestore($restored, $outputId, factsCarried: $carried->isSuccess());

        $this->logger->info('Wrote the earlier track properties back into ' . LogText::path($path) . '.', LogCategory::forClass(self::class));

        return Result::successWithArray([
            'restored_media_file_id'   => $newId,
            'restored_path'            => $path,
            'superseded_media_file_id' => $outputId,
            'source_path'              => $path,
        ], 'Track properties written back.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
