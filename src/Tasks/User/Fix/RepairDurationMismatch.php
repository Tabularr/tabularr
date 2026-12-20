<?php

declare(strict_types=1);

namespace App\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\SubtitleTrimReport;
use DI\DependencyException;
use DI\NotFoundException;

#[Task(
    key          : '8721b91f',
    label        : 'Repair Duration Mismatch',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It cuts what runs past the video at the end of the longest video track, a time it measures rather than guesses, and a gap past the Auto-Trim Limit is only reported, so no cut is left for a person to move.',
    ]),
    description  : 'A container, audio track, or subtitle track that runs past the video is cut at the video\'s end, and missing durations are restored by a remux.',
    icon         : 'fa-wrench',
    category     : 'fix',
    defaults     : [
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'ignore_diff_seconds' => self::DEFAULT_IGNORE_DIFF_SECONDS,
        'auto_trim_seconds'   => self::DEFAULT_AUTO_TRIM_SECONDS,
    ],
    optionsSchema: [
        [
            'key'         => 'ignore_diff_seconds',
            'type'        => 'number',
            'label'       => 'Duration Difference Tolerance',
            'description' => 'The file needs no repair when neither its container nor an audio or subtitle track runs past the longest video track by more than this. A trim succeeds when it reaches this tolerance.',
            'min'         => 0,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'auto_trim_seconds',
            'type'        => 'number',
            'label'       => 'Auto-Trim Limit',
            'description' => 'A file whose container or track runs past the video by more than this is reported without trimming. A gap this big usually means the file is damaged rather than merely truncated, or that a subtitle much longer than the video is the wrong subtitle.',
            'min'         => 0,
            'unit'        => 'seconds',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    notice: [
        'message' => 'Repair cuts the container and every audio and subtitle track at the end of the video. Retry attempts can trim up to 4 additional seconds from the end.',
        'type' => 'warning',
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::Ffmpeg],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        'Every file it repairs' => [ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class RepairDurationMismatch extends AbstractBatchProcessor
{
    /**
     * Both of these are seconds of duration difference.
     *
     * Nothing here looks at a file's age or at silence, so the task-scoped names say the
     * unit out loud rather than borrowing a general flag whose help string described
     * something else.
     */
    public const int DEFAULT_IGNORE_DIFF_SECONDS = 10;

    public const int DEFAULT_AUTO_TRIM_SECONDS = 60;

    #[SkipReason(when: 'The container and every audio and subtitle track end within *Duration Difference Tolerance* of the longest video track, after any remux.')]
    private const string DURATIONS_MATCH = 'The durations already match';

    #[SkipReason(when: 'The container or a track runs past the video by more than *Auto-Trim Limit*, so the task reports the file and leaves it as it was.', blocked: true)]
    private const string OVER_TRIM_LIMIT = 'The difference of {seconds} s is over the {limit} s that is trimmed automatically';

    #[SkipReason(when: 'The container ends before the longest video track by more than *Duration Difference Tolerance*, and no track runs past it. A trim only shortens a file, so the task reports the file and leaves it as it was.', blocked: true)]
    private const string CONTAINER_SHORT = 'The container ends {seconds} s before the video, so there is nothing to trim';

    public function __construct(
        Config                $config,
        LoggerInterface       $logger,
        ResultHandler         $resultHandler,
        private readonly MediaInfoService      $mediainfoService,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly FfmpegProcessor       $ffmpegProcessor,
        private readonly OutputTempPathProvider      $outputTempPaths,
        private readonly TaskRunFileFactory      $taskRunFileFactory,
        private readonly SubtitlesWorkflow     $subtitlesWorkflow,
        private readonly SubtitleTrackProvider $subtitleTrackProvider,
        private readonly MkvMergeProvider      $mkvMergeProvider,
        private readonly TaskRunOptions        $taskRunOptions,
        private readonly TrackLabels           $trackLabels,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Read live at every use site and never latched, because this object is a DI singleton
     * and one worker drains many jobs.
     */
    private function ignoreDiffSeconds(): int
    {
        return Cast::toInt(
            $this->taskRunOptions->get('ignore_diff_seconds', self::DEFAULT_IGNORE_DIFF_SECONDS),
            self::DEFAULT_IGNORE_DIFF_SECONDS,
        );
    }

    private function autoTrimSeconds(): int
    {
        return Cast::toInt(
            $this->taskRunOptions->get('auto_trim_seconds', self::DEFAULT_AUTO_TRIM_SECONDS),
            self::DEFAULT_AUTO_TRIM_SECONDS,
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $originalResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($originalResult->isFailure()) {
            return Result::parsingFailure('Could not read the durations')->withCause($originalResult);
        }
        $durationData = $this->dataToDurationArray($originalResult->getValue());

        if ($this->needsRemux($durationData) && !$this->runOptions->isDryRun()) {
            $claim = $this->claimFileForMutation($taskRunFile);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
        }

        $remuxResult = $this->remuxIfNecessary($taskRunFile, $durationData, $this->runOptions)
            ->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return $remuxResult;
        }

        if ($remuxResult->getValue()->wouldChange) {
            return $remuxResult;
        }

        // A held output leaves the original in place, so a second read would find the
        // missing durations again and fail the file. The next run compares the durations
        // of the accepted file.
        if ($remuxResult->getValue()->changed && $taskRunFile->holdsOutput()) {
            return $remuxResult;
        }

        $originalResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($originalResult->isFailure()) {
            return Result::parsingFailure('Could not read the durations')->withCause($originalResult);
        }
        $durationData = $this->dataToDurationArray($originalResult->getValue());

        if ($durationData['mkv'] === 0.0 || $this->getLongestDuration($durationData['video']) === 0.0) {
            $this->logger->error(LogText::path($taskRunFile->getRealPath()));
            return Result::invalidMetadataFailure('Could not read the durations');
        }

        $videoDuration = $this->getLongestDuration($durationData['video']);
        $overrun = self::pastVideoBy($durationData);

        if ($overrun <= $this->ignoreDiffSeconds()) {
            if ($remuxResult->getValue()->changed) {
                return $remuxResult;
            }
            $shortBy = $videoDuration - $durationData['mkv'];

            return ItemResult::unchanged($shortBy > $this->ignoreDiffSeconds()
                ? TaskSkip::of(self::CONTAINER_SHORT, seconds: sprintf('%g', round($shortBy, 1)))
                : TaskSkip::of(self::DURATIONS_MATCH));
        }

        $this->logger->info('A container or track runs past the video:');
        $this->logger->debug('Video Duration : ' . $this->ConvertToText($videoDuration));
        $this->logger->debug('MKV Duration   : ' . $this->ConvertToText($durationData['mkv']));
        $this->logger->debug('Audio Duration : ' . $this->ConvertToText($this->getLongestDuration($durationData['audio'])));
        $this->logger->debug('Sub Duration   : ' . $this->ConvertToText($this->getLongestDuration($durationData['text'])));

        if ($overrun > $this->autoTrimSeconds()) {
            return $remuxResult->getValue()->changed
                ? $remuxResult
                : ItemResult::unchanged(TaskSkip::of(self::OVER_TRIM_LIMIT, seconds: sprintf('%g', round($overrun, 1)), limit: (string) $this->autoTrimSeconds()), 'The file cannot be trimmed automatically because its duration difference exceeds the threshold.');
        }

        $pastTheVideo = $this->pastTheVideo($originalResult->getValue(), $videoDuration, $this->ignoreDiffSeconds());

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary('Would trim the file to ' . DurationFormatter::position($videoDuration))->withDetail($pastTheVideo))
                    ->build(),
                'Dry run: would trim automatically.',
            );
        }

        // A trim is attempted from here, so the file is claimed for the whole fix, covering
        // the subtitle trim, the ffmpeg trim and the install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // The subtitle trim comes first, because it cuts a cue that spans the video's end,
        // where the stream cut below keeps the whole cue.
        $this->logger->verbose('Subtitle-first attempt: trim/embed subtitles...');
        $subtitleResult = $this->trimSubtitles($taskRunFile)->log($this->resultHandler, __METHOD__);
        $staged = null;
        $stagedTracks = null;
        if ($subtitleResult->isFailure()) {
            $this->logger->info('Subtitle-first attempt failed.');
            $subtitleAttempt = FileReport::failure($subtitleResult);
        } else {
            ['report' => $subtitleAttempt, 'tracks' => $stagedTracks, 'staged' => $staged] = $subtitleResult->getValue();
        }

        if ($staged !== null && $stagedTracks !== null) {
            $stagedOverrun = $this->overrunOf($staged)->log($this->resultHandler, __METHOD__);
            if ($stagedOverrun->isFailure()) {
                $this->subtitlesWorkflow->cleanupTempFiles($taskRunFile, $stagedTracks);
                return $stagedOverrun;
            }
            $this->logger->verbose('After subtitle trim - duration overrun: ' . $stagedOverrun->getValue() . ' seconds');

            if ($stagedOverrun->getValue() <= $this->ignoreDiffSeconds()) {
                $finalizeResult = $this->subtitlesWorkflow->finalize($taskRunFile, $stagedTracks, $staged)->log($this->resultHandler, __METHOD__);
                if ($finalizeResult->isSuccess()) {
                    $this->logger->info('Subtitle trim succeeded and was finalized.');
                    return Result::successWithObject(
                        (new ProcessOutcomeBuilder())
                            ->markChanged()
                            ->markNeedsUpdate()
                            ->report($subtitleAttempt->withDetail($pastTheVideo))
                            ->build(),
                    );
                }
                // The stream cut below starts again from the original.
                $this->logger->info('Subtitle-first attempt failed.');
                $subtitleAttempt = FileReport::failure(Result::runtimeFailure('Could not install the fixed file')->withCause($finalizeResult));
                $this->subtitlesWorkflow->cleanupTempFiles($taskRunFile, $stagedTracks);
                $staged = null;
                $stagedTracks = null;
            }
        }

        // Prepare the ffmpeg processor settings both attempts share. The trim writes the
        // source's own container, and finalize() installs it under the source's extension.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);
        $this->ffmpegProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setFinalize(false);

        $cut = $this->cutAtTheVideo($taskRunFile, $videoDuration, $staged);
        if ($stagedTracks !== null) {
            // The cut read the staged subtitles and wrote its own file, so they are spent.
            $this->subtitlesWorkflow->cleanupTempFiles($taskRunFile, $stagedTracks);
        }
        if ($cut->isFailure()) {
            return $cut;
        }

        $finalizeResult = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::runtimeFailure('Could not install the fixed file')->withCause($finalizeResult);
        }

        ['seconds' => $cutAt, 'unread' => $unread, 'kept' => $kept] = $cut->getValue();
        $trimmed = FileReport::summary('Trimmed the file to ' . DurationFormatter::position($kept ?? $cutAt));
        $trimReport = UnreadPart::reported($trimmed, $unread, $cutAt, $kept)
            ->withDetail(FileReportDetail::text($subtitleAttempt->summary));
        foreach ($subtitleAttempt->details as $detail) {
            $trimReport = $trimReport->withDetail($detail);
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report($trimReport->withDetail($pastTheVideo))
                ->build(),
        );
    }

    /**
     * Cuts every stream at the video's end with a stream copy, reading `$staged` when the
     * subtitle trim left one. A copy that still reads long is cut one second shorter, up to
     * five attempts. It answers the length the kept copy was cut at, and what of the source could not
     * be read, with the length that was kept of one that could not.
     *
     * @return Result<array{seconds: float, unread: string, kept: float|null}>
     */
    private function cutAtTheVideo(TaskRunFile $taskRunFile, float $videoDuration, ?string $staged): Result
    {
        $tryTrim = $videoDuration;
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            // One fresh path per attempt. The random suffix is what makes the derived temp
            // name unique, without inventing a source file that does not exist.
            $tempResult = $this->outputTempPaths
                ->forSource($taskRunFile->getRealPath())
                ->log($this->resultHandler, __METHOD__);
            if ($tempResult->isFailure()) {
                return Result::fileSystemFailure('Could not create the output file')->withCause($tempResult);
            }
            try {
                $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempResult->getValue());
            } catch (DependencyException|NotFoundException $e) {
                return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
            }

            $this->logger->verbose("Trim attempt $attempt: Fast stream copy trim...");

            $trimResult = $this->ffmpegProcessor->trimToVideoDuration($taskRunFile, $tryTrim, $tempTaskRunFile->getRealPath(), $staged)
                ->log($this->resultHandler, __METHOD__);
            if ($trimResult->isFailure()) {
                return Result::runtimeFailure('Could not trim the file')->withCause($trimResult);
            }

            $overrunResult = $this->overrunOf($tempTaskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($overrunResult->isFailure()) {
                return $overrunResult;
            }
            $this->logger->verbose('After fast trim - duration overrun: ' . $overrunResult->getValue() . ' seconds');

            if ($overrunResult->getValue() <= $this->ignoreDiffSeconds()) {
                $this->logger->verbose('Fast trim succeeded (difference within tolerance).');

                $unread = $trimResult->getValue();
                $output = $unread === '' ? null : $this->mediainfoService->getMediaInfoForPathInMemory($tempTaskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);

                return Result::successWithArray(['seconds' => $tryTrim, 'unread' => $unread, 'kept' => $output !== null && $output->isSuccess() ? $output->getValue()->general?->duration : null]);
            }

            $this->ffmpegProcessor->cleanup();
            $tryTrim--;
        }

        // The final cleanup runs only on failure, so a good file is never deleted.
        // finalize() usually handles the move and the rename already, and this is the
        // backstop.
        $this->ffmpegProcessor->cleanup();

        return Result::commandFailure('The trimmed file still has a duration mismatch');
    }

    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
        $this->ffmpegProcessor->cleanup();
    }

    /**
     * A step that changed nothing, such as a remux the durations did not need or a subtitle
     * trim that found nothing to trim. The caller goes on to the next step, and the report
     * reaches the task monitor only as a detail of the file's verdict.
     *
     * @return Result<ProcessOutcome>
     */
    private static function step(FileReport $report, string $logMessage): Result
    {
        return Result::successWithObject(ProcessOutcome::evaluated()->withReport($report), $logMessage, LogLevel::Verbose);
    }

    /**
     * @return array{mkv: float, video: list<float>, audio: list<float>, text: list<float>}
     * @phpstan-impure
     */
    private function dataToDurationArray(MediaInfoRecord $data): array
    {
        /** @var array{mkv: float, video: list<float>, audio: list<float>, text: list<float>} $durationData */
        $durationData = ['mkv' => 0.0, 'video' => [], 'audio' => [], 'text' => []];

        $durationData['mkv'] = $data->general === null ? 0.0 : ($data->general->duration ?? 0.0);
        foreach ($data->videoTracks as $track) {
            if ($track->duration !== null) {
                $durationData['video'][] = $track->duration;
            }
        }
        foreach ($data->audioTracks as $track) {
            if ($track->duration !== null) {
                $durationData['audio'][] = $track->duration;
            }
        }
        foreach ($data->textTracks as $track) {
            if ($track->duration !== null) {
                $durationData['text'][] = $track->duration;
            }
        }
        if (count($durationData['video']) === 0 || !is_numeric($durationData['video'][0])) {
            $durationData['video'][0] = 0.0;
        }
        if (count($durationData['audio']) === 0 || !is_numeric($durationData['audio'][0])) {
            $durationData['audio'][0] = 0.0;
        }
        if (count($durationData['text']) === 0 || !is_numeric($durationData['text'][0])) {
            $durationData['text'][0] = 0.0;
        }

        return [
            'mkv' => $durationData['mkv'],
            'video' => array_values($durationData['video']),
            'audio' => array_values($durationData['audio']),
            'text' => array_values($durationData['text']),
        ];
    }

    /**
     * Missing durations require a remux when the container and video are not both positive.
     *
     * @param array{mkv: float, video: list<float>, audio: list<float>, text: list<float>} $durationData
     */
    private function needsRemux(array $durationData): bool
    {
        if ($durationData['mkv'] > 0 && $this->getLongestDuration($durationData['video']) > 0) {
            return false;
        }

        return $durationData['mkv'] === 0.0 || ($durationData['video'][0] ?? 0.0) === 0.0;
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param array{mkv: float, video: list<float>, audio: list<float>, text: list<float>} $durationData
     * @param-out mixed $durationData
     * @param RunOptions $runOptions
     * @return Result<ProcessOutcome>
     */
    private function remuxIfNecessary(TaskRunFile $taskRunFile, array &$durationData, RunOptions $runOptions): Result
    {
        if (!$this->needsRemux($durationData)) {
            return self::step(FileReport::summary('The container and video durations are present'), 'No remux necessary.');
        }
        $remux = false;

        if (!is_numeric($durationData['mkv']) || $durationData['mkv'] === 0.0) {
            $this->logger->verbose('No MKV Duration Found:');
            $durationData['mkv'] = 0.0;
            $remux = true;
        }

        if (count($durationData['video']) === 0 || !is_numeric($durationData['video'][0]) || $durationData['video'][0] === 0.0) {
            $this->logger->verbose('No Video Duration Found:');
            $durationData['video'][0] = 0.0;
            $remux = true;
        }

        if (!$remux) {
            return self::step(FileReport::summary('The container and video durations are present'), 'No remux necessary.');
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary('Would remux to restore the missing durations'))
                    ->build(),
            );
        }

        // mkvmerge remuxes an MKV and FFmpeg remuxes every other format into its own
        // container, so restoring the durations never converts the file.
        $processor = $this->remuxProcessorResolver->resolvePrimaryProcessor($taskRunFile);
        $processor->setIsDryRun($runOptions->isDryRun());
        $processor->setIsIgnoreErrors($runOptions->isIgnoreErrors());
        $processor->setFinalize(true);

        $remuxResult = $processor->remux($taskRunFile, isRepair: true)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::runtimeFailure('Could not remux the file')->withCause($remuxResult);
        }
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(UnreadPart::reported(FileReport::summary('Remuxed to restore the missing durations'), $remuxResult->getValue()))
                ->build(),
        );
    }

    /**
     * @param float $num
     * @return string
     */
    private function ConvertToText($num): string
    {
        $hours = (int) ($num / 60 / 60);
        $num -= ($hours * 60 * 60);
        $minutes = (int) ($num / 60);
        $num -= ($minutes * 60);
        $seconds = (int) ($num);

        $hours = str_pad((string) $hours, 2, '0', STR_PAD_LEFT);
        $minutes = str_pad((string) $minutes, 2, '0', STR_PAD_LEFT);
        $seconds = str_pad((string) $seconds, 2, '0', STR_PAD_LEFT);
        return "$hours:$minutes:$seconds";
    }

    /**
     * @param float[] $numbers
     * @return float
     */
    private function getLongestDuration(array $numbers): float
    {
        if (empty($numbers)) {
            return 0;
        }
        return (float) max($numbers);
    }

    /**
     * How far the durations of the file at `$path` are from its video's, read from MediaInfo as
     * {@see mismatch()} measures it. A file with no container or video duration fails.
     *
     * @return Result<float>
     */
    private function overrunOf(string $path): Result
    {
        $mediainfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($path)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::runtimeFailure('Could not read the output durations')->withCause($mediainfoResult);
        }
        $durationData = $this->dataToDurationArray($mediainfoResult->getValue());

        if ($durationData['mkv'] === 0.0 || $this->getLongestDuration($durationData['video']) === 0.0) {
            return Result::runtimeFailure('Could not read the output durations');
        }

        return Result::successWithFloat(self::mismatch($durationData));
    }

    /**
     * How far the container and the longest audio and subtitle tracks run past the longest video
     * track, in seconds, which is what a trim can cut. Zero or less means nothing runs past it.
     *
     * @param array{mkv: float, video: list<float>, audio: list<float>, text: list<float>} $durationData
     */
    private static function pastVideoBy(array $durationData): float
    {
        return max([$durationData['mkv'], ...$durationData['audio'], ...$durationData['text']])
            - max([0.0, ...$durationData['video']]);
    }

    /**
     * {@see pastVideoBy()} or how far the container falls short of the video, whichever is more,
     * because an output is accepted only when its container agrees either way.
     *
     * @param array{mkv: float, video: list<float>, audio: list<float>, text: list<float>} $durationData
     */
    private static function mismatch(array $durationData): float
    {
        return max(self::pastVideoBy($durationData), max([0.0, ...$durationData['video']]) - $durationData['mkv']);
    }

    /**
     * The report's row of what runs past `$video` by more than `$tolerance`: the container and
     * each audio and subtitle track, named as Find Tracks Longer Than Video names them.
     */
    private function pastTheVideo(MediaInfoRecord $record, float $video, int $tolerance): FileReportDetail
    {
        $labels = [];
        $container = $record->general->duration ?? 0.0;
        if ($container - $video > $tolerance) {
            $labels[] = 'Container +' . self::seconds($container - $video);
        }
        foreach ($this->trackLabels->withDurations($record) as [$name, $duration]) {
            if ($duration !== null && $duration - $video > $tolerance) {
                $labels[] = $name . ' +' . self::seconds($duration - $video);
            }
        }

        return FileReportDetail::tags(
            'Past the video',
            array_map(static fn(string $label): array => ['text' => $label], $labels),
            FileReportTagTone::Found,
        );
    }

    private static function seconds(float $seconds): string
    {
        return number_format($seconds, 1, '.', '') . ' s';
    }

    /**
     * Cuts each SRT and ASS track of an MKV at the video's end, in every language, and
     * stages the result without installing it. The value names the staged file and its
     * tracks, both null when nothing needed cutting, and the report says what happened.
     *
     * @return Result<array{report: FileReport, tracks: ?SubtitleTrackCollection, staged: ?string}>
     */
    private function trimSubtitles(TaskRunFile $taskRunFile): Result
    {
        $nothing = static fn(string $summary, string $logMessage): Result => Result::successWithArray(
            ['report' => FileReport::summary($summary), 'tracks' => null, 'staged' => null],
            $logMessage,
            LogLevel::Verbose,
        );

        // The subtitle trim re-embeds with mkvmerge, which writes only Matroska.
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $nothing('Subtitle trimming repairs MKV files only', 'Subtitle-first attempt skipped: it rewrites MKV files only.');
        }

        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();
        $getTracksResult = $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)->log($this->resultHandler, __METHOD__);
        if ($getTracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($getTracksResult);
        }
        $tracks = $getTracksResult->getValue();

        if ($tracks->isEmpty()) {
            return $nothing('No subtitle track', 'Subtitle-first attempt skipped: no subtitles found.');
        }

        if (!$this->subtitleTrackProvider->hasTracks($tracks, ['ext' => SubtitleFormat::trimmableExtensions()])) {
            return $nothing('No SRT or ASS subtitle', 'Subtitle-first attempt skipped: no SRT/ASS subtitles found.');
        }

        /** @var array{tracks: array<int, array{type: string, properties: array<string, bool|float|int|string>}>, container?: array{properties: array{duration?: float}}} $data */
        $videoDuration = $this->getVideoDurationFromMkvMerge($data);
        if ($videoDuration === null) {
            return Result::invalidMetadataFailure("Could not read the video's duration");
        }

        $result = $this->subtitlesWorkflow->extractTrimEmbed($taskRunFile, $tracks, $videoDuration, null, null, finalize: false)
            ->log($this->resultHandler, __METHOD__);
        // On a failure or an unchanged trim the staged temp files belong to this attempt and
        // nothing downstream reads them, so they are dropped before the verdict goes up.
        if ($result->isFailure()) {
            $this->subtitlesWorkflow->cleanupTempFiles($taskRunFile, $tracks);
            return Result::runtimeFailure('Could not trim the subtitles')->withCause($result);
        }

        $trim = $result->getValue();
        $report = SubtitleTrimReport::of($trim, $videoDuration, 'SRT or ASS');
        if ($trim->trimmed === [] || $trim->embeddedFile === null) {
            $this->subtitlesWorkflow->cleanupTempFiles($taskRunFile, $tracks);
            // Nothing needed trimming. That is not a failure of this file, so the caller
            // goes on to the stream cut rather than logging an error that did not happen.
            return Result::successWithArray(['report' => $report, 'tracks' => null, 'staged' => null], $result->getMessage(), LogLevel::Verbose);
        }

        $report = new FileReport('Trimmed ' . CountFormatter::withNoun(count($trim->trimmed), 'subtitle', 'subtitles') . " to the video's duration", $report->details);

        return Result::successWithArray(['report' => $report, 'tracks' => $tracks, 'staged' => $trim->embeddedFile], 'Subtitles trimmed and staged.', LogLevel::Verbose);
    }

    /**
     * @param array{tracks: array<int, array{type: string, properties: array<string, bool|float|int|string>}>, container?: array{properties: array{duration?: float}}} $jsonData
     * @return float|null
     */
    private function getVideoDurationFromMkvMerge(array $jsonData): ?float
    {
        foreach ($jsonData['tracks'] ?? [] as $track) {
            if (($track['type'] ?? '') !== 'video') {
                continue;
            }

            $props = $track['properties'] ?? [];

            if (isset($props['tag_duration'])
                && preg_match('/^(\d{2}):(\d{2}):(\d{2})\.(\d{9})$/', (string) $props['tag_duration'], $m)) {
                $hours = (int) $m[1];
                $minutes = (int) $m[2];
                $seconds = (int) $m[3];
                $nanos = (int) $m[4];

                return $hours * 3600 + $minutes * 60 + $seconds + $nanos / 1_000_000_000.0;
            }

            if (isset($props['duration'])) {
                return (float) $props['duration'] / 1_000_000_000.0;
            }
        }

        if (isset($jsonData['container']['properties']['duration'])) {
            return (float) $jsonData['container']['properties']['duration'] / 1_000_000_000.0;
        }

        return null;
    }
}
