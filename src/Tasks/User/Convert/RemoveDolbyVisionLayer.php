<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\DolbyVision\DolbyVisionContainer;
use App\MediaProcessing\DolbyVision\DolbyVisionRewriter;
use App\MediaProcessing\DolbyVision\DolbyVisionStream;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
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
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Facts\LiveFileQuery;

/**
 * Takes the Dolby Vision data out of a video and keeps the picture under it, for players that show
 * Dolby Vision badly. Every picture is copied as it is, so nothing is encoded again.
 *
 * The picture under the data is the one a player without Dolby Vision shows: HDR10 under profiles
 * 7, 8.1, and 10.1, SDR under 8.2 and 10.2, and HLG under 8.4 and 10.4. Profile 5 has none,
 * because its picture is in a color space only a Dolby Vision player decodes, and so has any
 * profile whose compatibility MediaInfo leaves empty, such as 10.0. Without the Dolby Vision data
 * such a video shows wrong colors, mostly green and purple, so this task leaves it as it is and
 * says why.
 *
 * Removing profile 7's data also removes its enhancement layer, and a full one holds picture
 * detail that is then gone, which is why a profile 7 file is the one this task is unsure of, and
 * its output waits in Staged Files under Wait When Unsure, this task's own Finished Output.
 * FFmpeg does the removal, as {@see DolbyVisionRewriter} says, so the task needs no dovi_tool.
 */
#[Task(
    key             : '8b800b18',
    label           : 'Remove Dolby Vision Layer',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    // Before version 5 every preset held the value the panel showed, so one that holds this task's own
    // value of Finished Output follows the stricter of that value and the setting now.
    sharedOptionEarlierDefaults: [
        FinishedOutput::OPTION => [['version' => 5, 'value' => 'wait-when-unsure', 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It takes out the Dolby Vision data and copies every picture as it is, so the output holds no choice a person could correct, and a profile 7 enhancement layer it drops is said under ' . NameMark::OPEN . 'Wait When Unsure' . NameMark::CLOSE . '.',
    ]),
    description     : 'The Dolby Vision data is removed from videos and their HDR10, HLG, or SDR picture is kept, for players that show Dolby Vision badly.',
    icon            : 'fa-circle-half-stroke',
    category        : 'convert',
    defaults        : [
        'include_extensions'   => ['mkv', 'mp4', 'm4v', 'mov'],
        'skip_processed'       => false,
        FinishedOutput::OPTION => 'wait-when-unsure',
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    outputIsProcessed: true,
    requiredTools   : [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
    notice          : [
        'message' => 'The picture is copied without re-encoding. A Dolby Vision profile 5 file is left as it is, because without its Dolby Vision data its colors are wrong.',
        'type'    => 'info',
    ],
    toolsFor        : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::Ffprobe],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
    ],
    searchTerms: ['DV', 'strip'],
)]
class RemoveDolbyVisionLayer extends AbstractBatchProcessor
{
    #[SkipReason(when: 'No video track of the file has Dolby Vision, as MediaInfo reads it.')]
    private const string NO_DOLBY_VISION = 'No video track has Dolby Vision';

    #[SkipReason(when: 'The Dolby Vision video has no HDR10, HLG, or SDR picture under it, as profile 5 has none, so its colors are wrong without the Dolby Vision data.', blocked: true)]
    private const string NO_PICTURE_UNDER = 'Dolby Vision profile {profile} has no HDR10, HLG, or SDR picture under it, so its colors are wrong without the Dolby Vision data';

    #[SkipReason(when: 'The file is not an MKV, MP4, M4V, or MOV, the containers whose Dolby Vision configuration MediaInfo, FFmpeg, and mkvmerge all read.', blocked: true)]
    private const string OTHER_CONTAINER = 'Tabularr removes Dolby Vision only from MKV, MP4, M4V, and MOV files';

    #[SkipReason(when: 'The Dolby Vision video is neither HEVC nor AV1, such as the H.264 video of profile 9.', blocked: true)]
    private const string OTHER_CODEC = 'Tabularr removes Dolby Vision only from HEVC and AV1 video, and this video is {codec}';

    #[SkipReason(when: 'The video is AV1, and the FFmpeg Tabularr runs has no `dovi_rpu` filter, which FFmpeg 7.1 and later have.', blocked: true)]
    private const string NO_AV1_FILTER = 'This FFmpeg cannot remove Dolby Vision from AV1 video. FFmpeg 7.1 and later can';

    /** What Wait When Unsure says of a profile 7 file, whose enhancement layer the removal dropped. */
    private const string ENHANCEMENT_LAYER_DROPPED = 'the file had a profile 7 enhancement layer, which the removal dropped with any picture detail it held';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediainfoService,
        private readonly DolbyVisionRewriter $rewriter,
        private readonly FileInstaller $fileInstaller,
        private readonly LiveFileQuery $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** The videos with a stored video track whose HDR formats include Dolby Vision. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select(
            SqlFragment::raw("EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND mv.hdr_format LIKE '%Dolby Vision%')"),
            $allocator,
        );
    }

    /** @return Result<\App\Tasks\Batch\Results\ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($read);
        }
        /** @var list<MediaInfoVideo> $videoTracks */
        $videoTracks = array_values($read->getValue()->videoTracks);
        $stream = DolbyVisionStream::fromVideoTracks($videoTracks);
        if ($stream === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_DOLBY_VISION));
        }
        $picture = $stream->pictureUnderneath();
        if ($picture === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_PICTURE_UNDER, profile: $stream->profileName()));
        }
        if ($stream->codec !== 'HEVC' && $stream->codec !== 'AV1') {
            return ItemResult::unchanged(TaskSkip::of(self::OTHER_CODEC, codec: $stream->codec === '' ? 'of another kind' : $stream->codec));
        }
        $container = DolbyVisionContainer::forExtension($taskRunFile->getExtension());
        if ($container === null) {
            return ItemResult::unchanged(TaskSkip::of(self::OTHER_CONTAINER));
        }
        if ($stream->codec === 'AV1' && !$this->rewriter->hasDoviRpuFilter()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_AV1_FILTER));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(self::report($stream, $picture, true, null))->build(),
            );
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->logger->verbose('Removing Dolby Vision...');
        $written = $this->rewriter->remove($taskRunFile->getRealPath(), $container, $stream)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            if ($written->getMessage() === DolbyVisionRewriter::NO_DOVI_RPU_FILTER) {
                return ItemResult::unchanged(TaskSkip::of(self::NO_AV1_FILTER));
            }

            return Result::commandFailure('Could not remove the Dolby Vision data')->withCause($written);
        }
        $output = $written->getValue();

        $checked = $this->checkOutput($output->path, $stream, $videoTracks);
        if ($checked instanceof Result) {
            return Result::commandFailure('Could not check the new file')->withCause($checked);
        }
        if ($checked !== null) {
            return Result::commandFailure("The new file is not what was expected\n" . $checked);
        }

        $reviewReason = $this->holdWhenUnsure($taskRunFile, $stream->hasEnhancementLayer() ? self::ENHANCEMENT_LAYER_DROPPED : null, 'the new file waits');
        $installed = $this->fileInstaller->installNewVersion($taskRunFile, $output->path)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the new file')->withCause($installed);
        }
        $this->rewriter->cleanup($output->path);

        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->report(self::report($stream, $picture, false, $reviewReason))
            ->build();

        return Result::successWithObject($reviewReason === null ? $outcome : $outcome->needingALook($reviewReason));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->rewriter->cleanup();
    }

    /**
     * What is wrong with the new file as MediaInfo reads it, or null when no video track has
     * Dolby Vision, and the picture's track has the original's format, transfer, and frame count.
     * A read a time limit ended says nothing of the file, so its failure is the answer.
     *
     * @param list<MediaInfoVideo> $originalTracks
     * @return string|Result<never>|null
     */
    private function checkOutput(string $path, DolbyVisionStream $original, array $originalTracks): string|Result|null
    {
        $read = $this->mediainfoService->getMediaInfoForPathInMemory($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return WorkStops::in($read) === null ? 'MediaInfo could not read it' : $read;
        }
        /** @var list<MediaInfoVideo> $videoTracks */
        $videoTracks = array_values($read->getValue()->videoTracks);
        if (DolbyVisionStream::fromVideoTracks($videoTracks) !== null) {
            return 'MediaInfo still reads Dolby Vision in it';
        }
        $before = $originalTracks[$original->pictureVideoIndex()];
        // A two-track profile 7 file leaves its enhancement layer's track behind, so the picture
        // moves up to where the base layer was.
        $after = $videoTracks[$original->pictureVideoIndex()] ?? null;
        if ($after === null) {
            return 'it has no video track where the picture was';
        }
        if ($after->format !== $before->format || $after->transferCharacteristics !== $before->transferCharacteristics) {
            return 'its video is ' . $after->format . ' with ' . ($after->transferCharacteristics ?? 'no') . ' transfer, where the original is '
                . $before->format . ' with ' . ($before->transferCharacteristics ?? 'no') . ' transfer';
        }
        if ($before->frameCount !== null && $after->frameCount !== null && $before->frameCount !== $after->frameCount) {
            return 'MediaInfo reads ' . $after->frameCount . ' frames where the original has ' . $before->frameCount;
        }

        return null;
    }

    private static function report(DolbyVisionStream $stream, string $picture, bool $dryRun, ?string $reviewReason): FileReport
    {
        $report = FileReport::summary(
            ($dryRun ? 'Would remove' : 'Removed') . ' Dolby Vision profile ' . $stream->profileName()
            . ($dryRun ? ' and keep' : ' and kept') . ' the ' . $picture . ' picture',
        );

        return $reviewReason === null ? $report : $report->withDetail(FileReportDetail::text($reviewReason));
    }
}
