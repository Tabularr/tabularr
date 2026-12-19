<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Contracts\TakesFilesOutsideLibrariesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Plans\StagedTrackEdit;
use App\Tasks\Plans\StagedTrackEditEntry;
use App\Tasks\Plans\StagedTrackEditPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedCopyReplacer;
use App\Tasks\SubtitleApply\PlanRefusal;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;

/**
 * Writes the cues a person left in the Edit step of Edit Subtitles into subtitle tracks of a copy
 * of a video that waits in Staged Files, so Accept places the edited copy and Reject removes it,
 * and the video in the library stays as it is until then.
 *
 * It runs only from a {@see StagedTrackEditPlan}, so it cannot run on a schedule and is hidden from
 * the Task Picker. Each track's text is read out of the copy in the format the Edit step read it
 * in, {@see SubtitleCueEditor} writes the person's cues into it, and {@see EmbeddedTrackRewriter}
 * writes a new copy with the edited tracks in their places and every other track as it was, which
 * it proves before it returns. {@see StagedCopyReplacer} then puts the new copy in the place of the
 * old one in the row. A copy whose size or modified time changed since the Edit step read it is
 * left as it is, as Edit Subtitle Files leaves a file, because the person edited cues the copy no
 * longer holds.
 */
#[Task(
    key                  : 'c0729c4a',
    label                : 'Edit Subtitle Tracks in Staged Files',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAPlan,
    description          : 'Subtitle tracks of video copies that wait to be accepted are written with the cues a person edited, and the videos in the library stay as they are.',
    changeVerb           : 'edited',
    icon                 : 'fa-pen-to-square',
    category             : 'subtitles',
    defaults             : ['include_extensions' => ['mkv', 'mp4', 'm4v', 'mov'], 'skip_processed' => false],
    mutatesFiles         : true,
    leavesDiscTreesWhole : true,
    planClass            : StagedTrackEditPlan::class,
    requiresPlan         : true,
    // The plan is the input, so the file filters mean nothing here, and a copy that waits in
    // Staged Files is no file a media manager, a media server, or a player knows.
    sharedOptions        : false,
    acceptedSharedOptions: [],
    toolsFor             : [
        ToolFiles::MKV        => [ExternalTool::Ffmpeg, ExternalTool::MkvMerge, ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
    ],
)]
class EditSubtitleTracksInStagedFiles extends AbstractBatchProcessor implements ClosingNoteInterface, ProvidesOwnFilesInterface, RunStartProcessorInterface, TakesFilesOutsideLibrariesInterface
{
    use StartsRunFromTitles;
    use SkipsFilesOffThePlan;

    #[SkipReason(when: 'The *Edit Subtitles* plan names the copy, and its cues are the cues each track holds.')]
    private const string NO_EDIT = 'No cue of the subtitle tracks was edited';

    #[SkipReason(when: 'The copy the *Edit Subtitles* plan names was accepted or rejected in *Staged Files* before the run started.', blocked: true)]
    private const string NOT_WAITING = 'The copy no longer waits in *Staged Files*, because it was accepted or rejected';

    public function __construct(
        Config                                  $config,
        LoggerInterface                         $logger,
        ResultHandler                           $resultHandler,
        private readonly TaskPlanRegistry       $planRegistry,
        private readonly WaitingVideoTracks     $waitingTracks,
        private readonly SubtitleTrackText      $trackText,
        private readonly SubtitleCueEditor      $cueEditor,
        private readonly EmbeddedTrackRewriter  $rewriter,
        private readonly StagedCopyReplacer     $replacer,
        private readonly OutputTempPathProvider $outputTempPathProvider,
        private readonly FileTransfer           $fileTransfer,
        private readonly SubtitleHelper         $subtitleHelper,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The copies the plan names, in its order. They are given rather than walked, because a copy
     * that waits in Staged Files is in a `.tmp` folder, which a walk never enters.
     *
     * @return list<string>
     */
    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        return array_values(array_filter($this->runOptions->getFiles(), static fn(mixed $path): bool => is_string($path) && $path !== ''));
    }

    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return null;
    }

    /** Forgets the copies the run before left because they changed. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->forgetChangedFiles();
    }

    /** Names the copies the run left because they changed after Edit Subtitles read them. */
    #[\Override]
    public function closingNote(): string
    {
        return $this->changedFilesNote();
    }

    /**
     * A copy that waits in Staged Files is taken where it waits, which a Custom Folder puts outside
     * every library, by the same check the reads of Edit Subtitles make.
     */
    #[\Override]
    public function takesFileOutsideLibraries(string $path): bool
    {
        return $this->waitingTracks->at($path) !== [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $copy = $taskRunFile->getRealPath();
        $entry = $this->planRegistry->entryForPath($copy);
        if (!$entry instanceof StagedTrackEditEntry) {
            return $this->planSkip(PlanRefusal::NotPlanned, $copy, LogChannel::SUBTITLE_PLAN);
        }
        $waiting = array_values(array_filter($this->waitingTracks->at($copy), static fn(WaitingVideoTrack $track): bool => $track->stagedId === $entry->stagedId));
        if ($waiting === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NOT_WAITING))->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        $live = self::fingerprintOf($copy);
        if ($live === null) {
            return $this->planSkip(PlanRefusal::Unreadable, $copy, LogChannel::SUBTITLE_PLAN);
        }
        if (!$live->equals($entry->fingerprint())) {
            return $this->planSkip(PlanRefusal::Changed, $copy, LogChannel::SUBTITLE_PLAN);
        }
        $listed = [];
        foreach ($waiting as $track) {
            $listed[$track->track] = $track;
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $written = [];
        try {
            $rewrites = [];
            $cues = 0;
            foreach ($entry->tracks as $edit) {
                if (!isset($listed[$edit->track]) || $edit->cues === []) {
                    continue;
                }
                $content = $this->editedText($copy, $edit);
                if ($content->isFailure()) {
                    return $content;
                }
                ['bytes' => $bytes, 'changed' => $changed] = $content->getValue();
                if (!$changed) {
                    continue;
                }
                $path = $this->writeTrack($listed[$edit->track]->videoPath, $edit, $bytes);
                if ($path->isFailure()) {
                    return $path;
                }
                $written[] = $path->getValue();
                $rewrites[] = TrackRewrite::atSubtitleOrdinal($edit->track)->withContent($path->getValue());
                $cues += count($edit->cues);
            }
            if ($rewrites === []) {
                return ItemResult::unchanged(TaskSkip::of(self::NO_EDIT))->withCategory(LogChannel::SUBTITLE_PLAN);
            }
            $report = static fn(bool $dryRun): FileReport => FileReport::summary(NameMark::fromStars(
                ($dryRun ? 'Would write ' : 'Wrote ') . CountFormatter::withNoun($cues, 'cue', 'cues') . ' as they were edited into '
                . CountFormatter::withNoun(count($rewrites), 'subtitle track', 'subtitle tracks') . ' of the copy that waits in *Staged Files*',
            ));
            if ($this->runOptions->isDryRun()) {
                return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report(true))->build());
            }

            $rewritten = $this->rewriter->rewrite($taskRunFile, $rewrites, $waiting[0]->videoPath)->log($this->resultHandler, __METHOD__);
            if ($rewritten->isFailure()) {
                return Result::commandFailure('Could not write the edited subtitle tracks into a new copy')->withCause($rewritten);
            }
            $newCopy = $rewritten->getValue();
            $replaced = $this->replacer->replace($entry->stagedId, $copy, $newCopy)->log($this->resultHandler, __METHOD__);
            $this->subtitleHelper->keepTempFile($newCopy);
            if ($replaced->isFailure()) {
                return Result::fileSystemFailure('Could not put the edited copy in place of the copy that waits')->withCause($replaced);
            }
            $this->logger->info(NameMark::fromStars('The edited copy waits in *Staged Files*: ') . LogText::path($newCopy), LogChannel::SUBTITLE_PLAN);

            // Staged Files names the new copy, and the library records no copy, so it is declared
            // as a file the library does not track.
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($newCopy, OutputKind::AddUntracked))->report($report(false))->build());
        } finally {
            foreach ($written as $path) {
                if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
                    $this->logger->notice('Could not remove an edited subtitle track written for the mux: ' . LogText::path($path), LogChannel::SUBTITLE_PLAN);
                }
                $this->outputTempPathProvider->release($path);
            }
        }
    }

    /**
     * The track's text with the person's cues, and whether it differs from the text the track holds.
     * The Edit step showed the cues on the clock the player shows, so for a copy whose clock starts
     * far from 0 they are written on the copy's own clock, where the track keeps them.
     *
     * @return Result<array{bytes: string, changed: bool}>
     */
    private function editedText(string $copy, StagedTrackEdit $edit): Result
    {
        $text = $this->trackText->read($copy, $edit->track, $edit->format)->log($this->resultHandler, __METHOD__);
        if ($text->isFailure()) {
            return Result::commandFailure("Could not read a subtitle track of the copy\nsubtitle track " . ($edit->track + 1))->withCause($text);
        }
        $cues = $edit->cues;
        $shiftMs = $this->trackText->shiftMs($copy);
        if ($shiftMs !== 0) {
            $shown = $text->getValue();
            $text = $this->trackText->read($copy, $edit->track, $edit->format, onFileClock: true)->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return Result::commandFailure("Could not read a subtitle track of the copy\nsubtitle track " . ($edit->track + 1))->withCause($text);
            }
            $onFileClock = $this->cueEditor->onFileClock($shown, $text->getValue(), 'track.' . $edit->format, $cues, $shiftMs)->log($this->resultHandler, __METHOD__);
            if ($onFileClock->isFailure()) {
                return Result::commandFailure("Could not write the edited cues of a subtitle track\nsubtitle track " . ($edit->track + 1))->withCause($onFileClock);
            }
            $cues = $onFileClock->getValue();
        }
        $written = $this->cueEditor->write($text->getValue(), 'track.' . $edit->format, $cues)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure("Could not write the edited cues of a subtitle track\nsubtitle track " . ($edit->track + 1))->withCause($written);
        }
        ['bytes' => $bytes, 'changed' => $changed] = $written->getValue();

        return Result::successWithArray(['bytes' => $bytes, 'changed' => $changed && $bytes !== $text->getValue()]);
    }

    /**
     * Writes a track's edited text to a file the mux reads, among the outputs of the video in the
     * library, so it is written in the folder the new copy is.
     *
     * @return Result<string>
     */
    private function writeTrack(string $videoPath, StagedTrackEdit $edit, string $bytes): Result
    {
        $path = $this->outputTempPathProvider->forSource($videoPath, $edit->format, outputBytes: strlen($bytes))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not find a place for the edited subtitle track')->withCause($path);
        }
        $written = $this->fileTransfer->writeFile($path->getValue(), $bytes, TransferOptions::labeled('edit-staged-subtitle-track'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->outputTempPathProvider->release($path->getValue());

            return Result::fileSystemFailure('Could not write the edited subtitle track')->withCause($written);
        }

        return $path;
    }

    /** The copy's size and modified time now, or null when it cannot be read. */
    private static function fingerprintOf(string $path): ?SourceFingerprint
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));
        $stat = @stat(WindowsLongPath::forPhp($path));

        return $stat === false ? null : new SourceFingerprint($stat['size'], $stat['mtime']);
    }
}
