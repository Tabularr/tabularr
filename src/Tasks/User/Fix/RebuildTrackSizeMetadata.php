<?php

declare(strict_types=1);

namespace App\Tasks\User\Fix;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileRead;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\VideoBitrate;
use App\MediaInfo\VideoBitrateSource;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

#[Task(
    key          : 'aaaae92c',
    label        : 'Rebuild Track Size Metadata',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    keepsNoCopy  : true,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes track statistics it measures, not guesses, so the output holds no choice a person could correct.',
    ]),
    // mkvpropedit writes the statistics where the file stands, and File History holds no old ones.
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION . ' The statistics of an MKV are written into the file right away, unless ' . NameMark::OPEN . 'Rebuild File Container' . NameMark::CLOSE . ' is on.'],
    description  : 'Track size statistics are rebuilt when they disagree with the file size.',
    icon         : 'fa-weight-scale',
    category     : 'fix',
    defaults     : [
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'size_diff_ratio' => self::DEFAULT_SIZE_DIFF_RATIO,
        'force_remux'     => self::DEFAULT_FORCE_REMUX,
    ],
    optionsSchema: [
        [
            'key'         => 'size_diff_ratio',
            'type'        => 'number',
            'label'       => 'Stream Size Tolerance',
            'description' => 'Metadata counts as wrong when the stream sizes MediaInfo reports add up to more or less than the file size by over this share, or give no video size. 0.025 is 2.5%.',
            'min'         => 0,
            'max'         => 1,
            'step'        => 0.005,
            'unit'        => 'of the file size',
        ],
        [
            'key'         => 'force_remux',
            'type'        => 'checkbox',
            'label'       => 'Rebuild File Container',
            'description' => 'The file is rebuilt in its own container to repair its stream sizes, so an MP4 stays an MP4. When this is off, mkvpropedit rewrites the statistics of an MKV in place and other formats are skipped.',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        'An MKV repaired where it stands' => [ExternalTool::MkvPropEdit],
        'An MKV it rebuilds' => [ExternalTool::MkvMerge],
        'An MKV that mkvmerge rebuilds and leaves wrong' => [ExternalTool::Ffmpeg],
        'Any other file it rebuilds' => [ExternalTool::Ffmpeg],
        'Every file it repairs' => [ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    searchTerms: ['statistics tags'],
)]
class RebuildTrackSizeMetadata extends AbstractBatchProcessor
{
    /** Two and a half percent. */
    public const float DEFAULT_SIZE_DIFF_RATIO = 0.025;

    /** Off, so this task changes nothing until asked. RepairUnreadableContainers has its own copy. */
    public const bool DEFAULT_FORCE_REMUX = false;

    #[SkipReason(when: 'MediaInfo reports a video size, and its stream sizes differ from the file size by no more than *Stream Size Tolerance*.')]
    private const string SIZES_RIGHT = 'The track sizes are already right';

    #[SkipReason(when: 'The sizes are wrong, the file is not an MKV, and *Rebuild File Container* is off.', blocked: true)]
    private const string NOT_MKV = 'Only an MKV is repaired in place. Turn on *Rebuild File Container* to repair this video';

    public function __construct(
        Config                 $config,
        LoggerInterface        $logger,
        ResultHandler          $resultHandler,
        private readonly MediaInfoService       $mediainfoService,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly MediaInfoAnalyzer      $mediaInfoAnalyzer,
        private readonly MkvPropEditProcessor   $mkvPropEditProcessor,
        private readonly TaskRunFileFactory       $taskRunFileFactory,
        private readonly TaskRunOptions         $taskRunOptions,
        private readonly LiveFileQuery        $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The videos whose stored stream sizes {@see MediaInfoAnalyzer::isValidStreamSize()}
     * refuses against the size the scan recorded, those whose MediaInfo predates that size, so
     * the check reads it again, and the MKV files whose statistics tags the stored writer says
     * another program wrote, which {@see VideoBitrate::hasStatisticsOfAnotherFile()} takes as
     * wrong whatever their sizes add up to, and those another program than mkvmerge wrote whose
     * video's bitrate from the tags lies far from the file's, which
     * {@see VideoBitrate::hasFarStatisticsOfAnotherProgram()} takes as wrong too, with every file
     * whose bitrate figure waits to be worked out again. A byte of slack on each side keeps a file float
     * rounding could tip, and `json_valid()` keeps a malformed row from failing the query.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $ratio = $allocator->next();
        $muxer = VideoBitrate::programSql('sg.encoded_application');
        $writer = VideoBitrate::programSql('sw.statistics_writer');
        $farMuxer = VideoBitrate::programSql('fg.encoded_application');
        $far = VideoBitrateSource::FileFarFromTrack->value;
        // A file whose bitrate figure an older version of the rules worked out is judged by the check,
        // which works it out again. One that waits for the writer of its tags is judged by its sizes.
        $waits = MediaInfoDerivation::waitsSql('mediainfo_video_tracks', 'bit_rate_figure', 'mf.id') ?? '0';
        $where = new SqlFragment(<<<SQL
            COALESCE(mf.file_size, 0) <= 0
            OR (SELECT mg.source_size FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id) IS NOT mf.file_size
            OR EXISTS (
                SELECT 1 FROM (
                    SELECT SUM(tracks.video) AS video, SUM(tracks.bytes) AS bytes FROM (
                        SELECT 0 AS video, mg.stream_size AS bytes
                        FROM mediainfo_general_tracks mg WHERE mg.media_file_id = mf.id
                        UNION ALL
                        SELECT mv.stream_size, mv.stream_size FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id
                        UNION ALL
                        SELECT 0, ma.stream_size FROM mediainfo_audio_tracks ma WHERE ma.media_file_id = mf.id
                        UNION ALL
                        SELECT 0, CASE
                            WHEN mt.codec_id = 'S_HDMV/PGS'
                             AND CASE WHEN json_valid(mt.misc_json) THEN json_extract(mt.misc_json, '$.MuxingMode') END = 'zlib'
                            THEN mt.stream_size * 0.5
                            ELSE mt.stream_size
                        END
                        FROM mediainfo_text_tracks mt WHERE mt.media_file_id = mf.id
                    ) tracks
                ) sizes
                WHERE COALESCE(sizes.video, 0) = 0
                   OR COALESCE(sizes.bytes, 0) > mf.file_size * (1 + CAST({$ratio} AS REAL)) - 1
                   OR COALESCE(sizes.bytes, 0) < mf.file_size * (1 - CAST({$ratio} AS REAL)) + 1
            )
            OR EXISTS (
                SELECT 1 FROM mediainfo_general_tracks sg
                JOIN mediainfo_video_tracks sw ON sw.media_file_id = sg.media_file_id
                WHERE sg.media_file_id = mf.id
                  AND lower(trim(COALESCE(sg.format, ''))) = 'matroska'
                  AND {$muxer} <> 'mkvmerge'
                  AND {$writer} NOT IN ('', 'mkvpropedit', {$muxer})
                  AND (EXISTS (SELECT 1 FROM mediainfo_video_tracks ss WHERE ss.media_file_id = mf.id AND ss.stream_size > 0)
                    OR EXISTS (SELECT 1 FROM mediainfo_audio_tracks sa WHERE sa.media_file_id = mf.id AND sa.stream_size > 0))
            )
            OR EXISTS (
                SELECT 1 FROM mediainfo_general_tracks fg
                JOIN mediainfo_video_tracks fv ON fv.media_file_id = fg.media_file_id
                WHERE fg.media_file_id = mf.id
                  AND lower(trim(COALESCE(fg.format, ''))) = 'matroska'
                  AND {$farMuxer} <> 'mkvmerge'
                  AND fv.bit_rate_figure_source = '{$far}'
            )
            OR {$waits}
        SQL, [$ratio => [$this->sizeDiffRatio(), SQLITE3_FLOAT]]);

        return $this->liveFileQuery->select($where, $allocator);
    }

    /**
     * Read live at every use site and never latched, because this object is a DI singleton
     * and one worker drains many jobs.
     */
    private function sizeDiffRatio(): float
    {
        return Cast::toFloat(
            $this->taskRunOptions->get('size_diff_ratio', self::DEFAULT_SIZE_DIFF_RATIO),
            self::DEFAULT_SIZE_DIFF_RATIO,
        );
    }

    private function forceRemux(): bool
    {
        return Cast::toBool(
            $this->taskRunOptions->get('force_remux', self::DEFAULT_FORCE_REMUX),
            self::DEFAULT_FORCE_REMUX,
        );
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        // Check whether the stream size is already valid.
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        $filesize = FileRead::size($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($filesize->isFailure()) {
            return Result::fileSystemFailure('Could not check the track sizes')->withCause($filesize);
        }
        $isValidResult = $this->mediaInfoAnalyzer->isValidStreamSize($mediainfoResult->getValue(), $filesize->getValue(), $this->sizeDiffRatio())
            ->log($this->resultHandler, __METHOD__);
        if ($isValidResult->isFailure()) {
            return Result::commandFailure('Could not check the track sizes')->withCause($isValidResult);
        }
        $isValidStreamSize = $isValidResult->getValue();

        if ($isValidStreamSize) {
            return ItemResult::unchanged(TaskSkip::of(self::SIZES_RIGHT), 'File has valid stream size.');
        }

        if (!$this->forceRemux() && strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->skippedItem(TaskSkip::of(self::NOT_MKV), LogCategory::forClass(self::class));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary($this->forceRemux() ? 'Would rebuild the track sizes by remuxing' : 'Would rebuild the track sizes with mkvpropedit'))
                    ->build(),
            );
        }

        // A fix runs against the file from here, either an in-place mkvpropedit or a remux
        // and install, so it is claimed for the whole operation.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        if (!$this->forceRemux()) {
            // With remux disabled this uses MkvPropEditProcessor, which modifies the file
            // in place.
            $this->mkvPropEditProcessor->setIsDryRun($this->runOptions->isDryRun());
            $this->mkvPropEditProcessor->setFinalize(false);

            $statsResult = $this->mkvPropEditProcessor->addTrackStatistics($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($statsResult->isFileInUseNoOp()) {
                return HardLinkGuard::deferral($statsResult);
            }
            if ($statsResult->isFailure()) {
                return MatroskaHeaderKeeper::failureOf('Could not rebuild the track sizes with mkvpropedit', $statsResult);
            }

            // Check whether the fix succeeded.

            $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
                ->log($this->resultHandler, __METHOD__);
            if ($mediainfoResult->isFailure()) {
                return Result::commandFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
            }

            $filesize = FileRead::size($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($filesize->isFailure()) {
                return Result::fileSystemFailure('Could not check the track sizes')->withCause($filesize);
            }
            $isValidResult = $this->mediaInfoAnalyzer->isValidStreamSize($mediainfoResult->getValue(), $filesize->getValue(), $this->sizeDiffRatio())
                ->log($this->resultHandler, __METHOD__);
            if ($isValidResult->isFailure()) {
                return Result::commandFailure('Could not check the track sizes')->withCause($isValidResult);
            }
            $isValidStreamSize = $isValidResult->getValue();

            if (!$isValidStreamSize) {
                return Result::commandFailure('The track sizes are still wrong after mkvpropedit');
            }

            $finalizeResult = $this->mkvPropEditProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure('Could not install the fixed file')->withCause($finalizeResult);
            }

            $this->logger->info('File stream size fixed with mkvpropedit.');
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->markNeedsUpdate()
                    ->report(FileReport::summary('Rebuilt the track sizes with mkvpropedit'))
                    ->build(),
            );
        }

        // The processors to try, in order. Each keeps the file's container.
        /** @var array<int, array{processor: RemuxProcessorInterface, name: string}> $processors */
        $processors = $this->remuxProcessorResolver->resolveProcessorChain($taskRunFile);

        // Try each processor until the stream size is fixed or every one has failed.
        $success = false;
        $lastFailure = null;
        $processorName = '';
        foreach ($processors as $processorInfo) {
            /** @var RemuxProcessorInterface $processor */
            $processor = $processorInfo['processor'];
            $processorName = $processorInfo['name'];

            $processor->setIsDryRun($this->runOptions->isDryRun());
            $processor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
            $processor->setFinalize(false);

            $this->logger->verbose("Attempting remux with " . LogText::name($processorName) . "...");

            // @phpstan-ignore if.alwaysFalse
            if ($this->runOptions->isDryRun()) {
                return Result::successWithObject(
                    (new ProcessOutcomeBuilder())
                        ->markWouldChange()
                        ->report(FileReport::summary('Would rebuild the track sizes by remuxing'))
                        ->build(),
                );
            }

            $remuxResult = $processor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($remuxResult->isFailure()) {
                $lastFailure = Result::commandFailure('Could not remux the file')->withCause($remuxResult);
                continue;
            }

            $tempFile = $this->remuxProcessorResolver->resolveTempFile($processor);
            try {
                $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
            } catch (DependencyException|NotFoundException $e) {
                return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
            }

            $mediainfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
                ->log($this->resultHandler, __METHOD__);
            if ($mediainfoResult->isFailure()) {
                $lastFailure = Result::commandFailure('Could not read the output file')->withCause($mediainfoResult);
                continue;
            }
            $filesize = FileRead::size($tempTaskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($filesize->isFailure()) {
                $lastFailure = Result::fileSystemFailure('Could not check the track sizes')->withCause($filesize);
                continue;
            }
            $isValidResult = $this->mediaInfoAnalyzer->isValidStreamSize($mediainfoResult->getValue(), $filesize->getValue(), $this->sizeDiffRatio())
                ->log($this->resultHandler, __METHOD__);
            if ($isValidResult->isFailure()) {
                $lastFailure = Result::commandFailure('Could not check the track sizes')->withCause($isValidResult);
                continue;
            }
            $isValidStreamSize = $isValidResult->getValue();

            if (!$isValidStreamSize) {
                $this->logger->warning("File stream size was not fixed with " . LogText::name($processorName) . ".");
                $processor->cleanup(); // Clean up temp file before trying next processor
                continue;
            }

            $finalizeResult = $processor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                $lastFailure = Result::commandFailure('Could not install the fixed file')->withCause($finalizeResult);
                $processor->cleanup(); // Clean up temp file before trying next processor
                continue;
            }
            // The original is now in the trash, so no later processor may run against it.
            $success = true;
            break;
        }

        // Every processor failed.
        if (!$success) {
            return $lastFailure === null
                ? Result::commandFailure('The track sizes are still wrong after remuxing')
                : Result::commandFailure('The track sizes are still wrong after remuxing')->withCause($lastFailure);
        }

        $this->logger->info("File stream size fixed with processor: " . LogText::name($processorName) . ".");
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(FileReport::summary('Rebuilt the track sizes by remuxing'))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
    }
}
