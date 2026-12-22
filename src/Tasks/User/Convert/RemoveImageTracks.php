<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\StillImageFormat;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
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
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\TrackRemoval\ImageTrackRemovalSelection;

/** Removes still-image streams and optional image attachments while retaining real video. */
#[Task(
    key: 'c4b90b07',
    label: 'Remove Image Tracks',
    category: 'edit',
    icon: 'fa-image',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It removes only still images stored as video tracks, which no player shows as video, so the output holds no choice a person could correct.',
    ]),
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    changeVerb: 'edited',
    description: 'Cover images and other still images stored as video tracks are removed from MKV, MP4, M4V, and MOV files. Each file keeps its container.',
    notice: ['message' => 'A file is skipped when no real video track would remain.', 'type' => 'info'],
    defaults: ['include_extensions' => ['@video'], 'remove_image_attachments' => self::DEFAULT_REMOVE_IMAGE_ATTACHMENTS],
    optionsSchema: [
        ['key' => 'remove_image_attachments', 'type' => 'checkbox', 'label' => 'Remove Image Attachments', 'description' => 'MKV attachments with an image MIME type are removed. Fonts and other attachments stay.'],
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
    searchTerms: ['attached picture', 'thumbnail'],
)]
class RemoveImageTracks extends AbstractBatchProcessor
{
    public const bool DEFAULT_REMOVE_IMAGE_ATTACHMENTS = false;

    /**
     * The containers the rewrite keeps. Every other file is skipped before its tracks are read.
     *
     * @var list<string>
     */
    private const array CONTAINERS = VideoContainers::REWRITE_TRACKS;

    #[SkipReason(when: 'The file is in a container the task cannot rewrite, such as AVI, WebM, or an audio file.', blocked: true)]
    private const string OTHER_CONTAINER = 'Image tracks are removed from MKV, MP4, M4V, and MOV files only';

    #[SkipReason(when: 'The file has no still image stored as a video track and, with *Remove Image Attachments* on, no image attachment.')]
    private const string NO_IMAGES = 'The file has no image tracks or selected image attachments';

    #[SkipReason(when: 'The file has no video track other than its still images, so removing them would leave no video.', blocked: true)]
    private const string NO_REAL_VIDEO = 'No real video track would remain';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfo,
        private readonly ImageTrackRemovalSelection $selection,
        private readonly TrackRemovalWriter $writer,
        private readonly FileInstaller $installer,
        private readonly TaskRunOptions $taskOptions,
        private readonly LiveFileQuery $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The MKV, MP4, M4V and MOV files {@see ImageTrackRemovalSelection::hasCandidates()}
     * admits from their stored tracks. With Remove Image Attachments on, any of them with
     * attachments is selected, and the check limits those to MKV. `json_valid()` guards
     * each JSON read, because a malformed row would otherwise fail the whole query.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $image = StillImageFormat::sqlCondition('mv.format');
        $attachments = $this->removeImageAttachments()
            ? "\nOR CASE WHEN json_valid(mg.extra_json) THEN COALESCE(json_extract(mg.extra_json, '$.Attachments'), '') != '' END"
            : '';
        $allocator = new SqlPlaceholderAllocator();
        $where = SqlFragment::merge(
            '',
            SqlFragment::inList('LOWER(mf.file_extension)', self::CONTAINERS, $allocator),
            SqlFragment::raw(<<<SQL
                 AND (
                    EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND {$image})
                    OR EXISTS (
                        SELECT 1 FROM mediainfo_general_tracks mg
                        WHERE mg.media_file_id = mf.id AND (
                            COALESCE(mg.image_count, 0) > 0
                            OR CASE WHEN json_valid(mg.misc_json) THEN LOWER(json_extract(mg.misc_json, '$.Cover')) = 'yes' END{$attachments}
                        )
                    )
                )
            SQL),
        );

        return $this->liveFileQuery->select($where, $allocator);
    }

    private function removeImageAttachments(): bool
    {
        return Cast::toBool($this->taskOptions->get('remove_image_attachments', self::DEFAULT_REMOVE_IMAGE_ATTACHMENTS));
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $container = strtolower($taskRunFile->getExtension());
        if (!in_array($container, self::CONTAINERS, true)) {
            return ItemResult::skipped(TaskSkip::of(self::OTHER_CONTAINER));
        }
        $read = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($read);
        }
        $attachments = $container === 'mkv' && $this->removeImageAttachments();
        if (!ImageTrackRemovalSelection::hasCandidates($read->getValue(), $attachments)) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_IMAGES));
        }
        $selected = $this->selection->select($taskRunFile, $read->getValue(), $attachments)->log($this->resultHandler, __METHOD__);
        if ($selected->isFailure()) {
            return Result::invalidMetadataFailure('Could not identify the image tracks')->withCause($selected);
        }
        $plan = $selected->getValue();
        if (!$plan->hasRealVideo) {
            return ItemResult::skipped(TaskSkip::of(self::NO_REAL_VIDEO));
        }
        if ($plan->items === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_IMAGES));
        }
        $verb = $this->runOptions->isDryRun() ? 'Would remove' : 'Removed';
        $counts = [];
        if ($plan->orders !== []) {
            $counts[] = CountFormatter::withNoun(count($plan->orders), 'image track', 'image tracks');
        }
        if ($plan->attachmentIds !== []) {
            $counts[] = CountFormatter::withNoun(count($plan->attachmentIds), 'image attachment', 'image attachments');
        }
        $report = FileReport::summary($verb . ' ' . implode(' and ', $counts))
            ->withDetail(FileReportDetail::tags($verb, $plan->items, FileReportTagTone::Removed));
        // A new name the Long Name Handling mode refuses skips the file in the batch processor, which
        // finds the refusal in the cause. A shortened name another file holds fails it.
        $planned = $this->installer->planNewVersionPath($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the edited file')->withCause($planned);
        }
        if ($this->runOptions->isDryRun()) {
            // A MOV whose copy would lose a language is skipped with the reason, as the real run skips it.
            $checked = $this->writer->checkInADryRun($taskRunFile, 'video', $plan->orders, byIndex: true)->log($this->resultHandler, __METHOD__);
            if ($checked->isFailure()) {
                return Result::commandFailure('Could not remove the image tracks', $checked->getLogLevel())->withCause($checked);
            }

            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }
        $claim = $this->claimFileForMutation($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $written = $this->writer->remove($taskRunFile, 'video', $plan->orders, $plan->attachmentIds, byIndex: true)->log($this->resultHandler, __METHOD__);
        if ($written->isFailureOrNoOp()) {
            return Result::commandFailure('Could not remove the image tracks')->withCause($written);
        }
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->writer->cleanup();
    }
}
