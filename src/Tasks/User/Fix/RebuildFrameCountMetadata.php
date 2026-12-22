<?php

declare(strict_types=1);

namespace App\Tasks\User\Fix;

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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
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
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

#[Task(
    key          : '229f8faa',
    label        : 'Rebuild Frame Count Metadata',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes frame counts it measures, not guesses, so the output holds no choice a person could correct.',
    ]),
    description  : 'Missing frame count metadata is rebuilt in MKV files.',
    icon         : 'fa-film',
    category     : 'fix',
    defaults     : ['include_extensions' => self::DEFAULT_TARGET_EXTS],
    optionsSchema: [],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    // Every repair is an mkvmerge remux.
    toolsFor: [
        'Every file it remuxes' => [ExternalTool::MkvMerge, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    searchTerms: ['statistics tags'],
)]
class RebuildFrameCountMetadata extends AbstractBatchProcessor implements UsesDetailedMediaInfoInterface
{
    /**
     * The task rebuilds a file whose stored MediaInfo has no frame count, and a fast read can
     * leave the count empty for a file that has one, so such a file is rebuilt only once its
     * Detailed MediaInfo is read.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        return DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::VideoFrameCount);
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it rebuilds the file, because a fast read can leave the frame count empty for a file that has one.");
    }

    /**
     * mkvmerge writes only Matroska, so the repair keeps a container only when it is MKV.
     *
     * @var list<string>
     */
    public const array DEFAULT_TARGET_EXTS = ['mkv'];

    #[SkipReason(when: 'The file is not an MKV, which a run reaches only when it lists another extension.', blocked: true)]
    private const string NOT_MKV = 'This task repairs MKV files only. Convert this video to MKV first';

    #[SkipReason(when: 'MediaInfo reads a frame count for the file already.')]
    private const string HAS_FRAME_COUNT = 'The file already records its frame count';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        private readonly MkvMergeProcessor $mkvMergeProcessor,
        private readonly MediaInfoAnalyzer $mediaInfoAnalyzer,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
        private readonly LiveFileQuery   $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The MKV files whose stored general track has no frame count, which is what
     * {@see MediaInfoAnalyzer::hasFrameCount()} refuses, and those with no stored record.
     * Any other container is skipped before its MediaInfo is read.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(SqlFragment::raw(<<<SQL
            LOWER(mf.file_extension) = 'mkv'
            AND NOT EXISTS (
                SELECT 1 FROM mediainfo_general_tracks mg
                WHERE mg.media_file_id = mf.id AND mg.frame_count IS NOT NULL
            )
        SQL), new SqlPlaceholderAllocator());
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->skippedItem(TaskSkip::of(self::NOT_MKV), LogCategory::forClass(self::class));
        }

        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }
        $hasFrameCountResult = $this->mediaInfoAnalyzer->hasFrameCount($mediainfoResult->getValue())
            ->log($this->resultHandler, __METHOD__);
        if ($hasFrameCountResult->isFailure()) {
            return Result::commandFailure('Could not read the frame count')->withCause($hasFrameCountResult);
        }
        $hasFrameCount = $hasFrameCountResult->getValue();

        if ($hasFrameCount) {
            return ItemResult::unchanged(TaskSkip::of(self::HAS_FRAME_COUNT), 'File has frame count');
        }

        $this->logger->verbose('FrameCount is Null. Trying to fix with mkvmerge remux.');

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary('Would rebuild the frame count'))
                    ->build(),
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->mkvMergeProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->mkvMergeProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->mkvMergeProcessor->setFinalize(false);

        $remuxResult = $this->mkvMergeProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withCause($remuxResult);
        }

        $tempFile = $this->mkvMergeProcessor->getTempFile();
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }

        $mediainfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::commandFailure('Could not read the output file')->withCause($mediainfoResult);
        }
        $hasFrameCountResult = $this->mediaInfoAnalyzer->hasFrameCount($mediainfoResult->getValue())
            ->log($this->resultHandler, __METHOD__);
        if ($hasFrameCountResult->isFailure()) {
            return Result::commandFailure('Could not read the frame count')->withCause($hasFrameCountResult);
        }
        $hasFrameCount = $hasFrameCountResult->getValue();

        if (!$hasFrameCount) {
            return Result::commandFailure('The output still has no frame count');
        }

        $finalizeResult = $this->mkvMergeProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::commandFailure('Could not install the fixed file')->withCause($finalizeResult);
        }
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(FileReport::summary('Rebuilt the frame count')->withDetail(FileReportDetail::text(CountFormatter::withNoun($mediainfoResult->getValue()->general->frameCount ?? 0, 'frame', 'frames'))))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->mkvMergeProcessor->cleanup();
    }
}
