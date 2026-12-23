<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Editing\EditedTrack;
use App\MediaProcessing\Subtitles\Editing\EditedTrackWriter;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SkipsMovedPlanTracks;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;

/**
 * Edit Subtitle Files for the text tracks inside a video: the cues a person left in the Edit step of
 * Edit Subtitles are written into each track the plan names, in its own position with its own
 * properties, in one rewrite of the video.
 *
 * It runs only from a {@see VideoSubtitlePlan} that carries each track's whole cue list, so it
 * cannot run on a schedule and is hidden from the Task Picker. A track is read and written by
 * {@see EditedTrackWriter}, {@see EmbeddedTrackRewriter} proves every other stream, attachment,
 * chapter, and tag before the new video is kept, and the install follows the Finished Output setting
 * as Fix, Clean, and Retime Embedded Subtitles do. A video whose size or modified time changed since
 * the Edit step read it is left as it is, because the person edited cues the video no longer holds.
 *
 * A person can change any time in the step, so a track it writes waits for a person to check it
 * again, as a subtitle file Edit Subtitle Files writes does.
 */
#[Task(
    key                  : 'b6201732',
    label                : 'Edit Embedded Subtitles',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    stagesOutput         : true,
    stagedAdjustment     : new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'Its output is the cues a person edited by hand, and ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' lists each edited track of the video that waits, whose cues open in the ' . NameMark::OPEN . 'Edit' . NameMark::CLOSE . ' step as they were saved.',
    ]),
    description          : 'Subtitle tracks inside videos are written with the cues edited in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . '.',
    changeVerb           : 'edited',
    icon                 : 'fa-pen-clip',
    category             : 'subtitles',
    defaults             : ['include_extensions' => ContainerFormat::EXTENSIONS, 'skip_processed' => false, 'check_file_use' => true],
    mutatesFiles         : true,
    leavesDiscTreesWhole : true,
    planClass            : VideoSubtitlePlan::class,
    requiresPlan         : true,
    // The plan is the input, so the file filters mean nothing here. The in-use check and the
    // request to rescan still do.
    sharedOptions        : false,
    acceptedSharedOptions: ['check_file_use', 'ask_connections_to_rescan'],
    toolsFor             : [
        ToolFiles::MKV        => [ExternalTool::Ffmpeg, ExternalTool::MkvExtract, ExternalTool::MkvMerge, ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
    ],
)]
class EditEmbeddedSubtitles extends AbstractBatchProcessor implements ClosingNoteInterface, RunStartProcessorInterface
{
    use StartsRunFromTitles;
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;

    #[SkipReason(when: 'The *Edit Subtitles* plan names the video, and its cues are the cues each track holds.')]
    private const string NO_EDIT = 'No cue of the subtitle tracks was edited';

    #[SkipReason(when: 'The *Edit Subtitles* plan names only tracks whose format Tabularr cannot write cues in.', blocked: true)]
    private const string NOT_WRITABLE = 'Tabularr cannot write cues in the format of the subtitle tracks';

    public function __construct(
        Config                                      $config,
        LoggerInterface                             $logger,
        ResultHandler                               $resultHandler,
        private readonly VideoSubtitlePlanAdmission $planAdmission,
        private readonly EditedTrackWriter          $trackWriter,
        private readonly EmbeddedTrackRewriter      $rewriter,
        private readonly SubtitlesWorkflow          $subtitlesWorkflow,
        private readonly SubtitleTrackProvider      $subtitleTrackProvider,
        private readonly MkvMergeProvider           $mkvMergeProvider,
        private readonly ContainerSubtitleTracks    $containerTracks,
        private readonly SubtitleHelper             $subtitleHelper,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Forgets the videos the run before left because they changed. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->forgetChangedFiles();
    }

    /** Names the videos the run left because they changed after Edit Subtitles read them. */
    #[\Override]
    public function closingNote(): string
    {
        return $this->changedFilesNote();
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogChannel::SUBTITLE_PLAN);
        }
        $tracksResult = $this->tracks($taskRunFile);
        $staleSkip = $this->staleMediaInfoSkip($tracksResult, $realPath, LogChannel::SUBTITLE_PLAN);
        if ($staleSkip !== null) {
            return $staleSkip;
        }
        if ($tracksResult->isFailure()) {
            return Result::dependencyFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        $tracks = $tracksResult->getValue();
        if ($this->planAdmission->tracksMoved($realPath, $tracks)) {
            return $this->trackMovedSkip($realPath, LogChannel::SUBTITLE_PLAN);
        }

        // The video is read, written again, and replaced from here on, so it is claimed for the
        // whole duration. A dry run never claims.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $dryRun = $this->runOptions->isDryRun();
        $prepared = $this->trackWriter->write($realPath, $realPath, $this->edits($realPath, $tracks), $dryRun)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return Result::commandFailure('Could not write the edited cues')->withCause($prepared);
        }
        $written = $prepared->getValue();
        if ($written->rewrites === []) {
            return ItemResult::unchanged(EditedTracksReport::withTracksLeft($written->unwritable === [] ? TaskSkip::of(self::NO_EDIT) : TaskSkip::of(self::NOT_WRITABLE), $written))->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        try {
            $report = EditedTracksReport::of($written, $dryRun);
            if ($dryRun) {
                // A MOV the rewrite would skip for a language its table lacks is skipped here too.
                $refused = $this->rewriter->checkInADryRun($taskRunFile)->log($this->resultHandler, __METHOD__);

                return $refused->isFailure() ? $refused : Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
            }
            $rewritten = $this->rewriter->rewrite($taskRunFile, $written->rewrites)->log($this->resultHandler, __METHOD__);
            if ($rewritten->isFailure()) {
                return Result::commandFailure('Could not write the edited subtitle tracks into the video')->withCause($rewritten);
            }
            $facts = EmbeddedTrackFacts::of($taskRunFile);
            foreach ($written->rewrites as $rewrite) {
                $facts = $facts->withRetimed(EmbeddedTrackFacts::trackKey($rewrite->expectedUid, (int) $rewrite->streamIndex));
            }
            $facts->recordOn($taskRunFile);

            $installed = $this->subtitlesWorkflow->finalize($taskRunFile, $tracks, $rewritten->getValue())->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::commandFailure('Could not write the edited subtitle tracks into the video')->withCause($installed);
            }

            // The install choke point recorded the replacement on the item, so no path is declared.
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
        } finally {
            $this->trackWriter->release($written);
        }
    }

    /** Removes the temp files of a video whose run stopped before its install. */
    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
    }

    /**
     * Each track the plan names, with its place among the video's subtitle tracks and its format.
     *
     * @return list<EditedTrack>
     */
    private function edits(string $realPath, SubtitleTrackCollection $tracks): array
    {
        $cues = $this->planAdmission->editedCues($realPath);
        $edits = [];
        foreach ($tracks as $index => $track) {
            /** @var SubtitleTrack $track */
            $order = $track->getStreamOrder();
            if ($order === null || !isset($cues[$order])) {
                continue;
            }
            $edits[] = new EditedTrack($track->getSourceKindOrder() ?? $index, $track->getExtension(), $cues[$order], TrackRewrite::atStreamIndex($order, $track->getUid()));
        }

        return $edits;
    }

    /**
     * The video's subtitle tracks: mkvmerge's for Matroska, and ffprobe's subtitle streams named
     * by the stored MediaInfo for any other container, numbered as each extractor numbers them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function tracks(TaskRunFile $taskRunFile): Result
    {
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
        }
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();

        return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)->log($this->resultHandler, __METHOD__);
    }
}
