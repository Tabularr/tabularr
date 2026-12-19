<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Metadata\Analyzers\LanguageTaggedStatistics;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

/**
 * Remuxes an MKV with ASS subtitles whose track statistics carry a tag language.
 *
 * Some players refuse the subtitles of such a file and play a black screen, and a remux with
 * a current mkvmerge writes the statistics without a language. The query finds the files
 * mkvmerge 21 to 55 wrote, and every file is checked with ffprobe before it is remuxed.
 * A folder run asks the library's MediaInfo first, so ffprobe reads only the files it
 * cannot rule out. The remux keeps the source's track order, because mkvmerge otherwise sorts the tracks by
 * type and the output must have the original's layout.
 */
#[Task(
    key          : '5eb1adbc',
    label        : 'Fix ASS Black Screen',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It only removes the language tags from the track statistics and copies every track as it is, so the output holds no choice a person could correct.',
    ]),
    description  : 'MKV files with ASS subtitles are remuxed when their track statistics carry a language tag, which stops some TVs from playing the subtitles. mkvmerge 21 to 55 wrote these tags.',
    changeVerb   : 'remuxed',
    icon         : 'fa-display',
    category     : 'subtitles',
    defaults     : [
        'include_extensions' => ['mkv'],
    ],
    optionsSchema: [],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    // FFprobe reads the statistics of every file the library cannot rule out, and mkvmerge
    // reads the track order and remuxes, so no file is fixed without both.
    toolsFor: [
        'A file the library cannot rule out' => [ExternalTool::Ffprobe],
        'A file it remuxes' => [ExternalTool::MkvMerge],
    ],
)]
class FixAssSubtitlePlayback extends AbstractBatchProcessor
{
    /** The oldest mkvmerge major version that writes only language-tagged statistics. */
    public const int OLDEST_MKVMERGE = 21;

    /** The newest mkvmerge major version that writes only language-tagged statistics. */
    public const int NEWEST_MKVMERGE = 55;

    /** The MediaInfo codec IDs of an ASS or SSA track, which the search query also lists. */
    private const array ASS_CODEC_IDS = ['S_TEXT/ASS', 'S_TEXT/SSA', 'S_ASS', 'S_SSA'];

    #[SkipReason(when: 'The file has no ASS or SSA subtitle track, as the MediaInfo in the library or FFprobe reads it.')]
    public const string NO_ASS_SUBTITLE = 'No ASS subtitle track';

    #[SkipReason(when: 'The MediaInfo in the library names no writer, or one other than mkvmerge 21 to 55, whose statistics carry no language.')]
    public const string OTHER_MUXER = "MKVToolNix's mkvmerge 21 to 55 did not write the file, so its subtitles show";

    #[SkipReason(when: 'FFprobe reads no track statistics tag that carries a language.')]
    public const string STATISTICS_HAVE_NO_LANGUAGE = 'The track statistics carry no language tag';
    public const string TAGGED_LABEL = 'Language-tagged statistics';

    public const string FAILED_READ = 'Could not read the track tags';
    public const string FAILED_ORDER = 'Could not read the track order';
    public const string FAILED_REMUX = 'Could not remux the file';
    public const string FAILED_OUTPUT = 'Could not read the output file';
    public const string FAILED_STILL_TAGGED = 'The output still has language-tagged statistics';
    public const string FAILED_TRACKS_DIFFER = 'The output does not have the same tracks as the original';
    public const string FAILED_INSTALL = 'Could not install the fixed file';

    public function __construct(
        Config                 $config,
        LoggerInterface        $logger,
        ResultHandler          $resultHandler,
        private readonly FfprobeClient          $ffprobe,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly TaskRunFileFactory     $taskRunFileFactory,
        private readonly ContainerLayoutReader  $layoutReader,
        private readonly MediaInfoRepository    $mediaInfoRepository,
        private readonly LiveFileQuery          $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * MKV files with an ASS or SSA track that mkvmerge 21 to 55 wrote. The version is read
     * from `encoded_application` because the parsed name and version columns are empty on
     * some rows.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $oldest = SqlFragment::placeholders([self::OLDEST_MKVMERGE], $allocator);
        $newest = SqlFragment::placeholders([self::NEWEST_MKVMERGE], $allocator);

        return $this->liveFileQuery->select(new SqlFragment(<<<SQL
            lower(mf.file_extension) = 'mkv'
            AND EXISTS (
                SELECT 1 FROM mediainfo_general_tracks mg
                WHERE mg.media_file_id = mf.id
                  AND mg.encoded_application LIKE 'mkvmerge v%'
                  AND CAST(substr(mg.encoded_application, 11) AS INTEGER) BETWEEN {$oldest->sql} AND {$newest->sql}
            )
            AND EXISTS (
                SELECT 1 FROM mediainfo_text_tracks mt
                WHERE mt.media_file_id = mf.id
                  AND mt.codec_id IN ('S_TEXT/ASS', 'S_TEXT/SSA', 'S_ASS', 'S_SSA')
            )
            SQL, $oldest->bindings + $newest->bindings), $allocator);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));

        $ruledOut = $this->ruledOutByLibrary($taskRunFile->getRealPath());
        if ($ruledOut !== null) {
            return ItemResult::unchanged($ruledOut);
        }

        // The library knows only the muxer version, so every remaining file is checked on disk.
        $before = $this->inspect($taskRunFile->getRealPath());
        if ($before->isFailure()) {
            return Result::commandFailure(self::FAILED_READ)->withCause($before);
        }
        $statistics = $before->getValue();

        if (!$statistics->hasAssSubtitle) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_ASS_SUBTITLE));
        }
        if ($statistics->tracks === []) {
            return ItemResult::unchanged(TaskSkip::of(self::STATISTICS_HAVE_NO_LANGUAGE));
        }

        $trackCount = CountFormatter::withNoun(count($statistics->tracks), 'track', 'tracks');

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report($this->report('Would remux to rewrite the statistics of ' . $trackCount, $statistics, FileReportTagTone::Found))
                    ->build(),
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $layout = $this->layoutReader->read($taskRunFile->getRealPath(), ContainerFormat::Matroska)->log($this->resultHandler, __METHOD__);
        if ($layout->isFailure()) {
            return Result::commandFailure(self::FAILED_ORDER)->withCause(Result::commandFailure('mkvmerge could not list the tracks')->withCause($layout));
        }
        $order = self::sourceTrackOrder($layout->getValue());

        $processor = $this->remuxProcessorResolver->resolvePrimaryProcessor($taskRunFile);
        $processor->setIsDryRun($this->runOptions->isDryRun());
        $processor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $processor->setFinalize(false);

        // The processor is a singleton, so the order is set for this remux only and replaces
        // whatever an earlier task left on it.
        if ($processor instanceof MkvMergeProcessor) {
            $processor->setTrackEditArgs([], $order);
        }
        $remuxResult = $processor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($processor instanceof MkvMergeProcessor) {
            $processor->setTrackEditArgs([], []);
        }
        if ($remuxResult->isFailure()) {
            return Result::commandFailure(self::FAILED_REMUX)->withCause($remuxResult);
        }

        $tempFile = $this->remuxProcessorResolver->resolveTempFile($processor);
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure(self::FAILED_OUTPUT . "\n" . $e->getMessage());
        }

        $after = $this->inspect($tempTaskRunFile->getRealPath());
        if ($after->isFailure()) {
            return Result::commandFailure(self::FAILED_OUTPUT)->withCause($after);
        }
        $output = $after->getValue();
        if ($output->tracks !== []) {
            return Result::commandFailure(self::FAILED_STILL_TAGGED);
        }
        if ($output->layout !== $statistics->layout) {
            return Result::commandFailure(
                self::FAILED_TRACKS_DIFFER . "\n"
                . 'Original: ' . implode(', ', $statistics->layout) . "\n"
                . 'Output: ' . implode(', ', $output->layout),
            );
        }

        $finalizeResult = $processor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::commandFailure(self::FAILED_INSTALL)->withCause($finalizeResult);
        }
        $taskRunFile->addWrittenSubtitleTracks(self::assTracks($layout->getValue()));

        // The install recorded the replacement on the item, and the reconciler derives the
        // lineage from it.
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report($this->report('Remuxed to rewrite the statistics of ' . $trackCount, $statistics, FileReportTagTone::Changed))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
    }

    /**
     * Why the library's MediaInfo rules the file out, or null when it does not. A file the
     * library has no MediaInfo for is not ruled out, so ffprobe still reads it.
     */
    private function ruledOutByLibrary(string $path): ?TaskSkip
    {
        $mediaFile = $this->mediaInfoRepository->findLiveMediaFileByPath($path);
        if ($mediaFile === null) {
            return null;
        }
        $general = $this->mediaInfoRepository->findGeneralRowByMediaFileId($mediaFile['id']);
        if ($general === null) {
            return null;
        }

        $application = is_string($general['encoded_application'] ?? null) ? $general['encoded_application'] : '';
        if (preg_match('/^mkvmerge v(\d+)/i', $application, $match) !== 1
            || (int) $match[1] < self::OLDEST_MKVMERGE
            || (int) $match[1] > self::NEWEST_MKVMERGE
        ) {
            return TaskSkip::of(self::OTHER_MUXER);
        }

        foreach ($this->mediaInfoRepository->findTextTrackRowsByMediaFileId($mediaFile['id']) as $track) {
            $codecId = is_string($track['codec_id'] ?? null) ? strtoupper($track['codec_id']) : '';
            if (in_array($codecId, self::ASS_CODEC_IDS, true)) {
                return null;
            }
        }

        return TaskSkip::of(self::NO_ASS_SUBTITLE);
    }

    /** @return Result<LanguageTaggedStatistics> */
    private function inspect(string $path): Result
    {
        $streams = $this->ffprobe->streamData($path, requireSuccessfulExit: true)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('ffprobe could not read the streams')->withCause($streams);
        }

        return Result::successWithObject(LanguageTaggedStatistics::fromFfprobeStreams($streams->getValue()));
    }

    /**
     * The `--track-order` selectors that keep every track of the source where it is.
     *
     * @return list<string>
     */
    private static function sourceTrackOrder(ContainerLayout $layout): array
    {
        return array_map(static fn(ContainerTrack $track): string => '0:' . $track->index, $layout->tracks);
    }

    /**
     * The ASS tracks the remux wrote again, each in its own place, with the same track of the
     * video the run read as its text before, so the run lists each one to view and compare.
     *
     * @return list<WrittenSubtitleTrack>
     */
    private static function assTracks(ContainerLayout $layout): array
    {
        $tracks = [];
        $ordinal = -1;
        foreach ($layout->tracks as $track) {
            if (!$track->isSubtitle()) {
                continue;
            }
            $ordinal++;
            if (WrittenSubtitleTrack::textFormatOf($track) === 'ass') {
                $tracks[] = new WrittenSubtitleTrack($ordinal, (string) $track->properties->name, 'ass', $ordinal, 'ass', true);
            }
        }

        return $tracks;
    }

    private function report(string $summary, LanguageTaggedStatistics $statistics, FileReportTagTone $tone): FileReport
    {
        $report = FileReport::summary($summary)
            ->withDetail(FileReportDetail::tags(self::TAGGED_LABEL, $statistics->tracks, $tone));
        if ($statistics->writingApplication !== null) {
            $report = $report->withDetail(FileReportDetail::text('Written by ' . $statistics->writingApplication));
        }

        return $report;
    }
}
