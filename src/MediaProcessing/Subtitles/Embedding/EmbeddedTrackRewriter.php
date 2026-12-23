<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\FileExtension;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\MatroskaCovers;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\SubtitleHelper;

/**
 * Rewrites chosen subtitle tracks of a video in one mux and returns the new file's temp path.
 *
 * Every other track is copied from the source. A changed track keeps its position, its UID
 * and every property the change does not set. The output is read back and compared with the
 * plan before it is returned, so a mux that dropped or reordered anything fails here rather
 * than reaching `FileInstaller`. Matroska and the MP4 family are supported, and anything
 * else is refused. The caller installs the output. A Matroska file that mkvmerge cannot read
 * whole, such as one with a DVB track ffmpeg wrote without headers, is read with ffprobe and
 * written with ffmpeg, and its proof also compares every attachment, chapter, and tag, so a file
 * that would lose any of them is refused with what it would lose.
 *
 * {@see addBeside()} adds new subtitle tracks instead, each right after the track it was made
 * from, and copies every source track as it was, with the same proof.
 *
 * Each proved output records on the video the subtitle tracks it wrote, as
 * {@see WrittenSubtitleTrack}, so every task that writes through it reports the tracks it wrote
 * without naming them itself.
 */
class EmbeddedTrackRewriter
{
    private const string WRITING = 'Writing the rewritten file';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly CommandRunner $commandRunner,
        private readonly OutputTempPathProvider $outputTempPaths,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly ContainerLayoutReader $layoutReader,
        private readonly RewriteCommandBuilder $commands,
        private readonly RewriteVerifier $verifier,
        private readonly UnreadSource $unreadSource,
        private readonly SubtitleInsertionPlanFactory $insertionPlans,
        private readonly MatroskaCovers $covers,
        private readonly Mp4TrackLanguages $movLanguages,
        private readonly Mp4StreamCopy $streamCopy,
    ) {}

    /** True when the rewrite supports the container of a file with this extension. */
    public function supports(string $extension): bool
    {
        return ContainerFormat::fromExtension($extension) !== null;
    }

    /**
     * `$outputFor` is the file whose output the new file is, which decides the folder it is written
     * in, and the source when null. A copy that waits in Staged Files is in the `.tmp` folder of its
     * video in the library, so Edit Subtitle Tracks in Staged Files names that video, and the new
     * copy is written beside the copy it replaces, not in a `.tmp` folder inside the `.tmp` folder.
     *
     * @param list<TrackRewrite> $rewrites
     * @return Result<string> The temp path of the rewritten file, beside the source.
     */
    public function rewrite(TaskRunFile $video, array $rewrites, ?string $outputFor = null): Result
    {
        $sourcePath = $video->getRealPath();
        $format = ContainerFormat::fromExtension($video->getExtension());
        if ($format === null) {
            return Result::invalidArgumentFailure(
                'Subtitle tracks can be rewritten only inside MKV, MP4, M4V, and MOV files: ' . LogText::path($sourcePath),
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $layoutResult = $this->layoutReader->read($sourcePath, $format, ffmpegWrites: true)->log($this->resultHandler, __METHOD__);
        if ($layoutResult->isFailure()) {
            return $layoutResult;
        }
        $layout = $layoutResult->getValue();

        $refusal = $this->refusal($layout);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal . ': ' . LogText::path($sourcePath), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $planResult = PlannedTrack::forLayout($layout, $rewrites)->log($this->resultHandler, __METHOD__);
        if ($planResult->isFailure()) {
            return $planResult;
        }
        $plan = $planResult->getValue();
        $changed = array_filter($plan, static fn(PlannedTrack $track): bool => $track->isChanged());
        if ($changed === []) {
            return Result::noOp('No subtitle track changes: ' . LogText::path($sourcePath));
        }
        foreach ($changed as $track) {
            $missing = $this->missingContent($track);
            if ($missing !== null) {
                return $missing;
            }
        }
        $refused = $this->languagesHeld($video, $plan)->log($this->resultHandler, __METHOD__);
        if ($refused->isFailure()) {
            return $refused;
        }

        $tempResult = $this->outputTempPaths
            ->forSource($outputFor ?? $sourcePath, $format === ContainerFormat::Matroska ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure($tempResult->getMessage());
        }
        $outputPath = $tempResult->getValue();
        $this->subtitleHelper->addTempFile($outputPath);

        $this->logger->verbose('Rewriting ' . count($changed) . ' of ' . count($plan) . ' tracks...');
        $written = match (true) {
            $layout->readWithFfprobe => $this->muxMatroskaWithFfmpeg($sourcePath, $layout, $plan, $outputPath),
            $format === ContainerFormat::Matroska => $this->muxMatroska($sourcePath, $layout, $plan, $outputPath),
            default => $this->muxMp4($sourcePath, $video->getExtension(), $plan, $outputPath),
        };
        $written->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->discard($outputPath);
            return $written;
        }

        $proof = $this->prove($layout, $plan, $outputPath, $format)->log($this->resultHandler, __METHOD__);
        if ($proof->isFailure()) {
            $this->discard($outputPath);
            return $proof;
        }

        $video->addWrittenSubtitleTracks(WrittenSubtitleTrack::rewritten($plan));

        return Result::successWithString($outputPath, 'Subtitle tracks rewritten.');
    }

    /**
     * Adds each new subtitle track right after the subtitle track it was made from, in one mux,
     * and copies every source track as it was, as {@see SubtitleTrackAddition} describes.
     *
     * @param list<SubtitleTrackAddition> $additions
     * @return Result<AddedSubtitleTracks> The temp path of the new file, beside the source, with
     *                                     where each new track stands in it, or a no-op when
     *                                     there is nothing to add.
     */
    public function addBeside(TaskRunFile $video, array $additions): Result
    {
        if ($additions === []) {
            return Result::noOp('No subtitle track to add.');
        }
        $sourcePath = $video->getRealPath();
        $format = ContainerFormat::fromExtension($video->getExtension());
        if ($format === null) {
            return Result::invalidArgumentFailure(
                'Subtitle tracks can be added only inside MKV, MP4, M4V, and MOV files: ' . LogText::path($sourcePath),
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $layoutResult = $this->layoutReader->read($sourcePath, $format, ffmpegWrites: true)->log($this->resultHandler, __METHOD__);
        if ($layoutResult->isFailure()) {
            return $layoutResult;
        }
        $layout = $layoutResult->getValue();
        $refusal = $this->refusal($layout);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal . ': ' . LogText::path($sourcePath), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $planResult = $this->insertionPlans->besideSources($layout, $additions)->log($this->resultHandler, __METHOD__);
        if ($planResult->isFailure()) {
            return $planResult;
        }
        $plan = $planResult->getValue();
        foreach ($plan->additions as $addition) {
            $missing = $this->missingContent($addition);
            if ($missing !== null) {
                return $missing;
            }
        }
        $refused = $this->languagesHeld($video, $plan->tracks)->log($this->resultHandler, __METHOD__);
        if ($refused->isFailure()) {
            return $refused;
        }

        $tempResult = $this->outputTempPaths
            ->forSource($sourcePath, $format === ContainerFormat::Matroska ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure($tempResult->getMessage());
        }
        $outputPath = $tempResult->getValue();
        $this->subtitleHelper->addTempFile($outputPath);

        $this->logger->verbose('Adding ' . CountFormatter::withNoun(count($plan->additions), 'subtitle track', 'subtitle tracks') . '...');
        $written = match (true) {
            $layout->readWithFfprobe => $this->muxMatroskaWithFfmpeg($sourcePath, $layout, $plan->tracks, $outputPath),
            $format === ContainerFormat::Matroska => $this->muxWithFfmpeg($this->commands->matroskaInsertSubtitles($sourcePath, $layout, $plan, $outputPath), $sourcePath, $outputPath),
            default => $this->muxMp4($sourcePath, $video->getExtension(), $plan->tracks, $outputPath),
        };
        $written->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->discard($outputPath);
            return $written;
        }

        $proof = $this->prove($layout, $plan->tracks, $outputPath, $format)->log($this->resultHandler, __METHOD__);
        if ($proof->isFailure()) {
            $this->discard($outputPath);
            return $proof;
        }

        $video->addWrittenSubtitleTracks(WrittenSubtitleTrack::added($plan));
        EmbeddedTrackFacts::of($video)->withAdded(array_column($plan->placements(), 'ordinal'))->recordOn($video);

        return Result::successWithObject(new AddedSubtitleTracks($outputPath, $plan->placements()), 'Subtitle tracks added.');
    }

    /**
     * Asks, in a dry run, the question a rewrite or an addition asks before it writes a MOV, whether a
     * track of the file holds a language QuickTime's table does not, which FFmpeg's MOV muxer writes
     * as no language, and writes nothing, so the dry run says the file would be skipped and why, as
     * the real run skips it. Every track keeps its language in a rewrite, so the file's own tracks are
     * asked. Nothing is read of a file in another container.
     *
     * @return Result<null>
     */
    public function checkInADryRun(TaskRunFile $video): Result
    {
        $format = ContainerFormat::fromExtension($video->getExtension());
        if ($format === null || !VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $video->getExtension())) {
            return Result::success();
        }
        $layout = $this->layoutReader->read($video->getRealPath(), $format, ffmpegWrites: true)->log($this->resultHandler, __METHOD__);
        if ($layout->isFailure()) {
            return $layout;
        }

        return $this->languagesHeld($video, array_map(PlannedTrack::unchanged(...), $layout->getValue()->tracks));
    }

    /**
     * The refusal of a MOV whose tracks, as planned, hold a language QuickTime's table does not,
     * asked of {@see Mp4TrackLanguages} before an output is claimed, so the file is skipped with the
     * reason rather than written with the language lost and refused by the check of the output. A
     * chapter track is written again from the chapters and keeps no language.
     *
     * @param list<PlannedTrack> $plan
     * @return Result<null>
     */
    private function languagesHeld(TaskRunFile $video, array $plan): Result
    {
        $languages = [];
        foreach ($plan as $track) {
            if ($track->source->kind !== TrackKind::Chapters) {
                $languages[] = (string) $track->properties->language;
            }
        }

        return $this->movLanguages->checkTheLanguages($video->getExtension(), $languages);
    }

    /** Why the rewrite refuses a layout, or null when it does not. */
    private function refusal(ContainerLayout $layout): ?string
    {
        if ($layout->format !== ContainerFormat::Mp4) {
            return null;
        }
        foreach ($layout->tracks as $track) {
            if ($track->kind === TrackKind::Data) {
                return 'The file carries a data stream that ffmpeg would not copy, ' . $track->describe();
            }
        }

        return null;
    }

    /** @return Result<never>|null */
    private function missingContent(PlannedTrack $track): ?Result
    {
        if (!$track->replacesContent()) {
            return null;
        }
        $contentPath = (string) $track->contentPath;
        if (!is_file(WindowsLongPath::forPhp($contentPath))) {
            return Result::fileNotFoundFailure('Subtitle file does not exist: ' . LogText::path($contentPath));
        }
        if (strtolower(FileExtension::of($contentPath)) === 'srt') {
            // mkvmerge and ffmpeg both refuse an empty SRT file, and a track cleaned of every
            // line is one.
            $written = $this->subtitleHelper->writePlaceholderIfEmpty($contentPath)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
        }

        return null;
    }

    /**
     * @param list<PlannedTrack> $plan
     * @return Result<null>
     */
    private function muxMatroska(string $sourcePath, ContainerLayout $layout, array $plan, string $outputPath): Result
    {
        $trackFiles = [];
        $result = Result::success();
        foreach ($plan as $track) {
            if (!$track->replacesContent()) {
                continue;
            }
            // Beside the output in its `.tmp/`, under a name no server reads, as the output waits.
            $trackFile = TempDirectoryNames::besideWaiting($outputPath, '.track' . $track->source->index . '.mkv');
            $trackFiles[$track->source->index] = $trackFile;
            // Recorded, so a run stopped during the mux leaves no track file in `.tmp/`.
            $this->outputTempPaths->recordWritten($trackFile, $sourcePath);
            $result = $this->runTool($this->commands->matroskaTrackFile($track, $trackFile), 'Wrapping the new ' . $track->source->describe());
            if ($result->isSuccess() && $track->source->uid !== '') {
                $result = $this->runTool($this->commands->matroskaTrackUid($trackFile, $track->source->uid), 'Restoring the UID of ' . $track->source->describe());
            }
            if ($result->isFailure()) {
                break;
            }
        }

        if ($result->isSuccess()) {
            $result = $this->runTool(
                $this->commands->matroskaRemux($sourcePath, $layout, $plan, $trackFiles, $outputPath),
                self::WRITING,
            );
            $result = $result->isFailure() ? $result : $this->readWhole($sourcePath, $outputPath);
        }

        foreach ($trackFiles as $trackFile) {
            if (is_file(WindowsLongPath::forPhp($trackFile)) && !@unlink(WindowsLongPath::forPhp($trackFile))) {
                $this->logger->warning('Could not remove a track file: ' . LogText::path($trackFile), LogCategory::forClass(self::class));
                continue;
            }
            $this->outputTempPaths->release($trackFile);
        }

        return $result;
    }

    /**
     * @param list<PlannedTrack> $plan
     * @return Result<null>
     */
    private function muxMp4(string $sourcePath, string $extension, array $plan, string $outputPath): Result
    {
        $muxer = (string) ContainerFormat::Mp4->ffmpegMuxer($extension);

        $command = $this->streamCopy->keepDolbyVision($this->commands->mp4Remux($sourcePath, $plan, $outputPath, $muxer), $sourcePath, $extension)->log($this->resultHandler, __METHOD__);

        if ($command->isFailure()) {
            return $command;
        }
        $written = $this->muxWithFfmpeg($command->getValue(), $sourcePath, $outputPath);

        return $written->isFailure() ? $written : $this->streamCopy->finish($command->getValue(), $sourcePath, $outputPath, $extension)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Writes a Matroska file mkvmerge cannot read whole with ffmpeg, with each cover attached again
     * from a file beside the output, which is removed once the mux ends.
     *
     * @param list<PlannedTrack> $plan
     * @return Result<null>
     */
    private function muxMatroskaWithFfmpeg(string $sourcePath, ContainerLayout $layout, array $plan, string $outputPath): Result
    {
        $covers = $this->covers->extract($sourcePath, $layout, $outputPath)->log($this->resultHandler, __METHOD__);
        if ($covers->isFailure()) {
            return $covers;
        }
        try {
            return $this->muxWithFfmpeg($this->commands->ffmpegMatroskaRemux($sourcePath, $layout, $plan, $outputPath, $covers->getValue()), $sourcePath, $outputPath);
        } finally {
            $this->covers->remove($covers->getValue());
        }
    }

    /**
     * Runs one command that writes the whole output, and checks that it read the source to its end.
     *
     * @return Result<null>
     */
    private function muxWithFfmpeg(CommandLine $command, string $sourcePath, string $outputPath): Result
    {
        $result = $this->runTool($command, self::WRITING);

        return $result->isFailure() ? $result : $this->readWhole($sourcePath, $outputPath);
    }

    /**
     * Whether the last command read the source to its end. The tracks it copied are cut short when
     * it did not, and the comparison with the plan counts tracks rather than what they hold.
     *
     * @return Result<null>
     */
    private function readWhole(string $sourcePath, string $outputPath): Result
    {
        return $this->unreadSource->failure($this->commandRunner->output(), [$sourcePath], $outputPath) ?? Result::success();
    }

    /**
     * Runs one tool. mkvmerge's exit code for warnings already counts as success in
     * {@see CommandRunner}. The most common warning is a subtitle file whose cues are out of
     * order, which mkvmerge sorts.
     *
     * @return Result<null>
     */
    private function runTool(CommandLine $command, string $step): Result
    {
        $run = $this->commandRunner->run($command)->log($this->resultHandler, __METHOD__);
        if ($run->isSuccess()) {
            return Result::success();
        }

        return Result::commandFailure($step . ' failed: ' . $run->getMessage())
            ->withCategory(LogCategory::forClass(self::class))->withCause($run);
    }

    /**
     * @param list<PlannedTrack> $plan
     * @return Result<null>
     */
    private function prove(ContainerLayout $source, array $plan, string $outputPath, ContainerFormat $format): Result
    {
        if (!is_file(WindowsLongPath::forPhp($outputPath))) {
            return Result::fileSystemFailure('The rewritten file was not written: ' . LogText::path($outputPath));
        }
        $outputLayout = ($source->readWithFfprobe ? $this->layoutReader->readWithFfprobe($outputPath) : $this->layoutReader->read($outputPath, $format))
            ->log($this->resultHandler, __METHOD__);
        if ($outputLayout->isFailure()) {
            return $outputLayout;
        }

        return $this->verifier->verify($source, $plan, $outputLayout->getValue());
    }

    private function discard(string $outputPath): void
    {
        if (is_file(WindowsLongPath::forPhp($outputPath)) && !@unlink(WindowsLongPath::forPhp($outputPath))) {
            $this->logger->warning('Could not remove a failed rewrite output: ' . LogText::path($outputPath), LogCategory::forClass(self::class));
        }
        $this->outputTempPaths->release($outputPath);
    }
}
