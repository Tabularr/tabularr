<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;

/** Removes selected stream orders through the container's remuxer and the shared installer. */
class TrackRemovalWriter
{
    public function __construct(
        private readonly ResultHandler $resultHandler,
        private readonly FileInstaller $fileInstaller,
        private readonly OutputTempPathProvider $outputTempPaths,
        private readonly CommandRunner $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly FfmpegProcessor $ffmpegProcessor,
        private readonly RunOptions $runOptions,
        private readonly UnreadSource $unreadSource,
    ) {}

    /**
     * Removes the tracks of one kind, and for an MKV the attachments, in one remux.
     *
     * @param 'audio'|'subtitle'|'video' $kind
     * @param list<?int> $orders
     * @param list<int> $attachmentIds mkvmerge attachment IDs, which start at 1
     * @param bool $byIndex Whether the orders of an MP4 are FFmpeg's stream indexes, which name a cover too
     * @return Result<null>
     */
    public function remove(TaskRunFile $file, string $kind, array $orders, array $attachmentIds = [], bool $byIndex = false): Result
    {
        if (!self::hasValidOrders($orders)) {
            return Result::invalidMetadataFailure('A ' . $kind . ' track to remove has no valid stream order')
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!self::hasValidOrders($attachmentIds) || array_any($attachmentIds, static fn(int $id): bool => $id === 0)) {
            return Result::invalidMetadataFailure('An attachment to remove has no valid attachment ID')
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($attachmentIds !== [] && strtolower($file->getExtension()) !== 'mkv') {
            return Result::invalidArgumentFailure('Attachments are removed from MKV files only', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($orders === [] && $attachmentIds === []) {
            return Result::logicFailure('No tracks were selected for removal');
        }
        $planned = $this->fileInstaller->planNewVersionPath($file)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }
        $ids = array_map(static fn(?int $id): string => (string) $id, $orders);
        if (strtolower($file->getExtension()) === 'mkv') {
            return $this->removeWithMkvMerge($file, $kind, $ids, $attachmentIds);
        }
        if (!in_array(strtolower($file->getExtension()), ['mp4', 'm4v', 'mov'], true)) {
            return Result::invalidArgumentFailure('This container does not support track removal', LogLevel::Error);
        }
        return $this->removeWithFfmpeg($file, $kind, $ids, $byIndex);
    }

    /**
     * Asks, in a dry run, the question the real run's copy of a MOV asks before it is written,
     * whether the copy keeps a track whose language a MOV cannot hold, and writes nothing, so the
     * dry run says the file would be skipped as the real run skips it. An MKV, an MP4, and an M4V
     * keep every language, so nothing is asked of them.
     *
     * @param 'audio'|'subtitle'|'video' $kind
     * @param list<?int> $orders
     * @param bool $byIndex Whether the orders are FFmpeg's stream indexes, which name a cover too
     * @return Result<null>
     */
    public function checkInADryRun(TaskRunFile $file, string $kind, array $orders, bool $byIndex = false): Result
    {
        if (!VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $file->getExtension()) || $orders === [] || !self::hasValidOrders($orders)) {
            return Result::success();
        }
        $this->ffmpegProcessor->setIsDryRun(true);
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);
        $checked = $this->ffmpegProcessor->applyTrackEdits($file, self::removalMaps(array_map(static fn(?int $id): string => (string) $id, $orders)), mapsIndexes: $byIndex)
            ->log($this->resultHandler, __METHOD__);
        $this->ffmpegProcessor->setIsDryRun(false);
        if ($checked->isFailure()) {
            // A refusal is the reason the file is skipped, as in a real run, and no error.
            $level = MovLanguageRefusal::in($checked) !== null ? LogLevel::Info : LogLevel::Error;

            return Result::commandFailure('Could not remove the ' . $kind . ' tracks', $level)->withCause($checked)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * Whether every order names a stream. A missing or negative order cannot be named to
     * mkvmerge or FFmpeg, so a caller refuses the file before anything is written.
     *
     * @param list<?int> $orders
     */
    public static function hasValidOrders(array $orders): bool
    {
        return !array_any($orders, static fn(?int $order): bool => $order === null || $order < 0);
    }

    /** Cleans the processor output after each file. */
    public function cleanup(): void
    {
        $this->ffmpegProcessor->cleanup();
    }

    /**
     * Remux an MKV with mkvmerge, dropping the removed tracks by track ID and the removed
     * attachments by attachment ID, and install the result. The output is Matroska, which
     * matches the source's container.
     *
     * MediaInfo's stream order for a Matroska file is the mkvmerge track ID, since both
     * number the tracks from zero in file order.
     *
     * @param 'audio'|'subtitle'|'video' $kind
     * @param list<string> $ids
     * @param list<int> $attachmentIds
     * @return Result<null>
     */
    private function removeWithMkvMerge(TaskRunFile $taskRunFile, string $kind, array $ids, array $attachmentIds): Result
    {
        $tempResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), 'mkv')
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure('Could not create the output file')->withCause($tempResult);
        }
        $tempFile = $tempResult->getValue();
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $tempFile)
            ->withWhen($ids !== [], '--' . $kind . '-tracks', '!' . implode(',', $ids))
            ->withWhen($attachmentIds !== [], '--attachments', '!' . implode(',', $attachmentIds))
            ->with($taskRunFile->getRealPath());
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $interrupted = $this->execCommand->timedOut() || $execResult->isNoOp();
        if ($interrupted || (!$this->runOptions->isIgnoreErrors() && $execResult->isFailure())) {
            // Clean up after a failure.
            $this->discard($tempFile);
            return Result::commandFailure('Could not remove the ' . $kind . ' tracks')->withCause($execResult);
        }
        $toolOutput = $this->execCommand->output();

        $problem = ProducedFile::problem($tempFile, 'Temporary file was not created or is empty.');
        if ($problem !== null) {
            $this->discard($tempFile);
            return Result::fileSystemFailure("Could not create the output file\n" . $problem);
        }
        $unread = $this->runOptions->isIgnoreErrors() ? null : $this->unreadSource->failure($toolOutput, [$taskRunFile->getRealPath()], $tempFile);
        if ($unread !== null) {
            $this->discard($tempFile);
            return $unread;
        }

        // Trash the original, install the remuxed output, rename the sidecars and record
        // the replacement transition on the item, all through the single install choke
        // point. This is a content replacement rather than a move, and the reconciler
        // derives the lineage from the recorded replacement.
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            $this->discard($tempFile);
            return Result::fileSystemFailure('Could not install the edited file')->withCause($installResult);
        }
        $this->outputTempPaths->release($tempFile);

        return Result::success($ids === [] ? 'Attachments removed with mkvmerge.' : ucfirst($kind) . ' tracks removed with mkvmerge.');
    }

    private function discard(string $tempFile): void
    {
        if (ProducedFile::delete($tempFile)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->outputTempPaths->release($tempFile);
        }
    }

    /**
     * The maps of a copy that keeps every stream but the removed ones.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private static function removalMaps(array $ids): array
    {
        $args = ['-map', '0'];
        foreach ($ids as $id) {
            array_push($args, '-map', '-0:' . $id);
        }

        return $args;
    }

    /**
     * Stream-copy an MP4-family file without the removed streams, keeping its
     * container, and install the result. Each track is located by its MediaInfo stream
     * order, or by its FFmpeg stream index where the caller read it with FFprobe.
     *
     * The processor keeps the chapters and the track titles through {@see Mp4StreamCopy}, as
     * it does for every MP4-family copy.
     *
     * @param 'audio'|'subtitle'|'video' $kind
     * @param list<string> $ids
     * @return Result<null>
     */
    private function removeWithFfmpeg(TaskRunFile $taskRunFile, string $kind, array $ids, bool $byIndex): Result
    {
        $args = self::removalMaps($ids);
        $this->ffmpegProcessor->setIsDryRun(false);
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);
        $this->ffmpegProcessor->setFinalize(true);

        $editResult = $this->ffmpegProcessor->applyTrackEdits($taskRunFile, $args, mapsIndexes: $byIndex)->log($this->resultHandler, __METHOD__);
        if ($editResult->isFailure()) {
            return Result::commandFailure('Could not remove the ' . $kind . ' tracks')->withCause($editResult)
                ->withCategory(LogCategory::forClass(self::class));
        }
        return $editResult;
    }
}
