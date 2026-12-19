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
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Contracts\HasReportMode;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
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

/** @return Result<null> */
#[Task(
    key          : '0714303e',
    label        : 'Repair Files Missing Audio or Video',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It rebuilds the container and copies every track as it is, so the output holds no choice a person could correct.',
    ]),
    description  : 'Videos whose audio or video track MediaInfo cannot see are reported, and remuxed when ' . NameMark::OPEN . 'Rebuild Unreadable Containers' . NameMark::CLOSE . ' is on.',
    icon         : 'fa-bandage',
    category     : 'fix',
    defaults     : [
        // An audio file has no video track, so it would read as damaged.
        'include_extensions'   => ['@video'],
        'check_file_use' => true,
        'skip_processed' => true,
        'write_log_file'        => true,
        'force_remux'    => self::DEFAULT_FORCE_REMUX,
    ],
    optionsSchema: [
        [
            'key'         => 'force_remux',
            'type'        => 'checkbox',
            'label'       => 'Rebuild Unreadable Containers',
            'description' => 'A file whose audio or video track MediaInfo cannot see is rebuilt in its own container, so an MP4 stays an MP4. When this is off, the task only reports what it found.',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    notice: [
        'message' => 'Remuxing can rebuild the container, but cannot recover missing media data.',
        'type' => 'warning',
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        'Every file it rebuilds' => [ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class RepairUnreadableContainers extends AbstractBatchProcessor implements HasReportMode
{
    /**
     * Off, so this task reports and changes nothing until asked. RebuildTrackSizeMetadata carries its
     * own copy, so the two can disagree within a run.
     */
    public const bool DEFAULT_FORCE_REMUX = false;

    #[SkipReason(when: 'MediaInfo sees at least one audio track and one video track in the file.')]
    private const string HAS_AUDIO_AND_VIDEO = 'The file has audio and video tracks';

    #[SkipReason(when: 'MediaInfo sees no audio track or no video track, and *Rebuild Unreadable Containers* is off, so the task only reports it.', blocked: true)]
    private const string REBUILD_OFF = 'The file is missing an audio or video track. *Rebuild Unreadable Containers* is off';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly MediaInfoService  $mediainfoService,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly LiveFileQuery   $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** A run with Rebuild Unreadable Containers off changes no file. */
    #[\Override]
    public function runOnlyReports(): bool
    {
        return !$this->rebuilds();
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The videos with no stored video track or no stored audio track, which is what
     * {@see hasAudioVideo()} refuses. An unreadable verdict stores a general row alone, so
     * it is selected, and so is a file with no stored record, which the check reads first.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(SqlFragment::raw(<<<SQL
            NOT EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id)
            OR NOT EXISTS (SELECT 1 FROM mediainfo_audio_tracks ma WHERE ma.media_file_id = mf.id)
        SQL), new SqlPlaceholderAllocator());
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $source = $this->mediainfoService->getMediaInfo($taskRunFile)->log($this->resultHandler, __METHOD__);
        $hasResult = $this->hasAudioVideo($source, $taskRunFile->getBaseName(), $before)->log($this->resultHandler, __METHOD__);
        if ($hasResult->isFailure()) {
            return $hasResult;
        }
        $hasAudioVideo = $hasResult->getValue();

        if ($hasAudioVideo) {
            return ItemResult::unchanged(TaskSkip::of(self::HAS_AUDIO_AND_VIDEO));
        }

        if (!$this->rebuilds()) {
            return ItemResult::unchanged(TaskSkip::of(self::REBUILD_OFF));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary('Would rebuild the container'))
                    ->build(),
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // mkvmerge rebuilds an MKV and FFmpeg rebuilds every other format into its own
        // container, so the repair never converts a file.
        $processor = $this->remuxProcessorResolver->resolvePrimaryProcessor($taskRunFile);
        $processor->setIsDryRun($this->runOptions->isDryRun());
        $processor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $processor->setFinalize(false);

        $remuxResult = $processor->remux($taskRunFile, isRepair: true)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::commandFailure('Could not remux the file')->withCause($remuxResult);
        }
        $unread = $remuxResult->getValue();

        $tempFile = $this->remuxProcessorResolver->resolveTempFile($processor);
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }

        $stated = $source->isSuccess() ? $source->getValue()->general?->duration : null;

        // The output has no library record until it is installed, so it is read from disk.
        $output = $this->mediainfoService->getMediaInfoForPathInMemory($tempTaskRunFile->getRealPath())
            ->log($this->resultHandler, __METHOD__);
        $rebuiltResult = $this->hasAudioVideo($output, $tempTaskRunFile->getBaseName(), $after)->log($this->resultHandler, __METHOD__);
        if ($rebuiltResult->isFailure()) {
            return Result::commandFailure('Could not read the output file')->withCause($rebuiltResult);
        }
        if (!$rebuiltResult->getValue()) {
            return Result::commandFailure('The rebuilt file still lacks an audio or video track, so the original is kept');
        }

        $kept = $output->isSuccess() ? $output->getValue()->general?->duration : null;

        $finalizeResult = $processor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::commandFailure('Could not install the fixed file')->withCause($finalizeResult);
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(UnreadPart::reported(FileReport::summary('Rebuilt the container'), $unread, $stated, $kept)
                    ->withDetail(FileReportDetail::text('Before: ' . $before))
                    ->withDetail(FileReportDetail::text('After: ' . $after)))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
    }

    /**
     * Whether a MediaInfo read sees an audio and a video track, with the counts for the
     * report. The source is read from the library and the output from disk.
     *
     * @param Result<MediaInfoRecord> $read
     * @return Result<bool>
     */
    private function hasAudioVideo(Result $read, string $name, ?string &$trackCounts): Result
    {
        $this->logger->debug('hasAudioVideo check for: ' . LogText::name($name), LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($read);
        }
        $mediainfo = $read->getValue();
        $trackCounts = CountFormatter::withNoun(count($mediainfo->videoTracks), 'video track', 'video tracks')
            . ', ' . CountFormatter::withNoun(count($mediainfo->audioTracks), 'audio track', 'audio tracks');
        if ($mediainfo->general === null
            || count($mediainfo->videoTracks) === 0
            || count($mediainfo->audioTracks) === 0) {
            return Result::successWithBool(false);
        }
        return Result::successWithBool(true);
    }

    private function rebuilds(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('force_remux', self::DEFAULT_FORCE_REMUX), self::DEFAULT_FORCE_REMUX);
    }
}
