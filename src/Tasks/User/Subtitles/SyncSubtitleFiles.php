<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\MediaProcessing\Subtitles\Speech\SpeechSync;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFileInstall;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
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
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * Moves and stretches the cue times of subtitle files beside their videos, the Basic Sync of
 * Edit Subtitles, archiving each original before an in-place edit. With the Sync Method Against
 * the Audio it lines each file up with the audio of its video instead, the Sync to Audio of
 * Edit Subtitles, which reads the video's speech profile first when none is kept, and leaves a
 * file the audio does not line up clearly as it was, with the reason in its report.
 *
 * {@see SubtitleRetimer} changes the times alone, so the file keeps its text, styling,
 * encoding and line endings.
 */
#[Task(
    key: 'e4fe9391',
    label: 'Retime Subtitle Files',
    writesFiles: true,
    schedulable: Schedulable::NeedsAJudgment,
    triggerable : Triggerable::NeedsAJudgment,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'sync',
    ]),
    description: 'Every cue of a subtitle file moves by an offset, its timing can be stretched to another frame rate, or the file is lined up with the audio of its video.',
    changeVerb: 'synced',
    icon: 'fa-stopwatch',
    category: 'subtitles',
    allowDuplicateWhileRunning: true,
    defaults: [
        'include_extensions' => self::DEFAULT_EXTENSIONS,
        'skip_processed' => false,
        'check_file_use' => true,
        ...SubtitleSyncTaskOption::DEFAULTS,
    ],
    resolvesSidecars: true,
    optionsSchema: SubtitleSyncTaskOption::FIELDS,
    planClass: SubtitleFilePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    searchTerms: ['sync', 'shift', 'delay', 'FPS'],
)]
class SyncSubtitleFiles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    public const array DEFAULT_EXTENSIONS = ['srt', 'vtt', 'ass', 'ssa'];

    #[SkipReason(when: 'The *Subtitle Time Offset* is 0 and the *Subtitle Speed Change* is *No Change*, so every cue would stay where it is.')]
    private const string NO_CHANGE = 'No timing change';

    #[SkipReason(when: 'The file holds no line the task reads as a cue time, such as an empty file or one in another format than its extension says.')]
    private const string NO_TIMING = 'No cue timing';

    #[SkipReason(when: 'The *Sync Method* is Against the Audio, and the audio does not line the subtitle up clearly, the subtitle has too few spoken lines, or the video has no audio track in the film\'s original language. The file is left as it was, and nobody knows whether it is in sync.', blocked: true)]
    private const string NOT_SYNCED_TO_SPEECH = 'Not synced to the audio, because {reason}';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and the lines already start with the speech.')]
    private const string IN_SYNC_WITH_SPEECH = 'Already in sync with the audio';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and Tabularr holds no video for the subtitle file to listen to, or could not read which video it belongs to.', blocked: true)]
    private const string NO_VIDEO = 'No video to listen to';

    #[SkipReason(when: 'The *Sync Method* is *Against the Audio*, and the run was stopped, or a library scan started, while Tabularr read the audio of the video.', blocked: true)]
    private const string SPEECH_READ_STOPPED = 'The read of the audio was stopped';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly SubtitleRetimer $retimer,
        private readonly TaskRunOptions $taskOptions,
        private readonly HardLinkGuard $hardLinkGuard,
        private readonly SubtitleFileInstall $subtitleInstall,
        private readonly FileTransfer $fileTransfer,
        private readonly OutputTempPathProvider $outputTempPathProvider,
        private readonly SubtitleFilePlanAdmission $planAdmission,
        private readonly SubtitleChecks $subtitleChecks,
        private readonly SpeechSync $speechSync,
        private readonly CueListLoader $cueLoader,
        private readonly SubtitleNameParser $names,
        private readonly TaskDeadline $deadline,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $refusal = $this->planAdmission->refusal($path);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $path, LogCategory::forClass(self::class));
        }
        if ($this->planAdmission->carriesLineChoices($path) && !$this->keepsLines($path)) {
            return $this->lineChoiceSkip($path, LogCategory::forClass(self::class));
        }
        $speech = SubtitleSyncTaskOption::againstTheSpeech($this->taskOptions);
        $change = null;
        if (!$speech) {
            $changeResult = SubtitleSyncTaskOption::change($this->taskOptions)->log($this->resultHandler, __METHOD__);
            if ($changeResult->isFailure()) {
                return Result::invalidArgumentFailure('The sync options are not valid', LogLevel::Error)->withCause($changeResult);
            }
            $change = $changeResult->getValue();
            if ($change->isNoChange()) {
                return ItemResult::skipped(TaskSkip::of(self::NO_CHANGE));
            }
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $read = SubtitleBytes::load($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::fileSystemFailure('Could not read the subtitle')->withCause($read);
        }
        $extension = strtolower(FileExtension::of($path));
        $weakMatch = null;
        if ($change === null) {
            $found = $this->speechChange($taskRunFile, $read->getValue(), $extension);
            if (!is_array($found)) {
                return $found;
            }
            [$change, $weakMatch] = $found;
        }
        $retimed = $this->retimer->retime($read->getValue(), $extension, $change)->log($this->resultHandler, __METHOD__);
        if ($retimed->isFailure()) {
            return $retimed->isParsingFailure()
                ? ItemResult::skipped(TaskSkip::of(self::NO_TIMING))
                : Result::parsingFailure('Could not sync the subtitle')->withCause($retimed);
        }
        $retiming = $retimed->getValue();
        $loss = $retiming->refusal();
        if ($loss !== null) {
            return Result::invalidArgumentFailure(SubtitleRetimer::TOO_MANY_REMOVED . "\n" . $loss, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $report = SubtitleSyncReport::of($change, [$retiming], $this->runOptions->isDryRun(), speech: $speech);
        // A weak match against the audio is what Wait When Unsure holds for a look.
        $reviewReason = $this->holdWhenUnsure($taskRunFile, $weakMatch, 'the synced subtitle waits');
        $holds = $this->holdsOutput() || $reviewReason !== null;
        // A linked subtitle is written where it stands, so the hard link policy runs first. A
        // staged copy replaces the file later and leaves its links alone.
        if (!$holds) {
            $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->runOptions->isDryRun())
                ->log($this->resultHandler, __METHOD__);
            if ($linked->isFileInUseNoOp()) {
                return HardLinkGuard::deferral($linked);
            }
            if ($linked->getFailureReason() instanceof WriteRefusal) {
                return HardLinkGuard::refusal($linked);
            }
            if ($linked->isFailure()) {
                return Result::fileSystemFailure('Could not give the hard-linked subtitle its own copy')->withCause($linked);
            }
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }
        if ($holds) {
            $tempResult = $this->outputTempPathProvider->forSource($path, $extension, outputBytes: strlen($retiming->text))->log($this->resultHandler, __METHOD__);
            if ($tempResult->isFailure()) {
                return Result::fileSystemFailure('Could not stage the subtitle')->withCause($tempResult);
            }
            $temp = $tempResult->getValue();
            $written = $this->fileTransfer->writeFile($temp, $retiming->text, TransferOptions::labeled('stage-synced-subtitle'))
                ->log($this->resultHandler, __METHOD__);
            $this->outputTempPathProvider->release($temp);
            if ($written->isFailure()) {
                return Result::fileSystemFailure('Could not stage the subtitle')->withCause($written);
            }
            $staged = ProcessOutcome::staged(new StagedFile($temp, $path, StagedFileRole::InPlace))->withReport($report);

            return Result::successWithObject($reviewReason === null ? $staged : $staged->needingALook($reviewReason));
        }
        $installed = $this->subtitleInstall->install($taskRunFile, $retiming->text, 'synced-subtitle');
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the changed subtitle')->withCause($installed);
        }
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
    }

    /**
     * The change that lines this file up with the audio of its video, with what makes the match
     * weak when the check is only fairly sure of it, or the result that leaves the file as it was:
     * a skip with the reason, or a no-op for a read the run stopped.
     *
     * @return array{SubtitleSyncChange, string|null}|Result<mixed>
     */
    private function speechChange(TaskRunFile $taskRunFile, string $text, string $extension): array|Result
    {
        $fileId = $taskRunFile->getMediaFileId();
        $video = $fileId === null ? null : $this->subtitleChecks->videoOfSubtitle($fileId)->log($this->resultHandler, __METHOD__);
        if ($video === null || $video->isFailure() || $video->getValue() === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_VIDEO));
        }
        $cues = $this->cueLoader->fromText($text, $extension, basename($taskRunFile->getRealPath()))->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return ItemResult::skipped(TaskSkip::of(self::NO_TIMING));
        }
        $language = $this->names->parse(basename($taskRunFile->getRealPath()))->languageCode;
        $checked = $this->speechSync->check(
            $video->getValue(),
            $cues->getValue(),
            $language === '' ? null : $language,
            SubtitleSyncTaskOption::audioStream($this->taskOptions),
            fn(): bool => $this->deadline->stopAsked(),
            SubtitleSyncTaskOption::speeds($this->taskOptions),
        )->log($this->resultHandler, __METHOD__);
        if ($checked->isNoOp()) {
            return ItemResult::unchanged(TaskSkip::of(self::SPEECH_READ_STOPPED));
        }
        if ($checked->isFailure()) {
            return Result::dependencyFailure('Could not listen to the audio of the video')->withCause($checked);
        }
        $check = $checked->getValue();
        if ($check->kind() === SpeechCheckKind::InSync) {
            return ItemResult::skipped(TaskSkip::of(self::IN_SYNC_WITH_SPEECH));
        }

        $change = $check->change();
        if ($change === null) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_SYNCED_TO_SPEECH, reason: SpeechCheckWords::reason($check)));
        }

        $chosen = SpeechKeptLines::chosen(
            $change,
            $cues->getValue()->cues,
            SubtitleSyncTaskOption::keepsEveryLine($this->taskOptions),
            $this->planAdmission->lineOverrides($taskRunFile->getRealPath()),
        );

        return [$chosen, SpeechCheckWords::weakMatch($check)];
    }

    /**
     * Whether the file's choices from Edit Subtitles keep lines a sync against the audio would
     * take out, which this task applies, where every other choice of a cue is one it refuses.
     */
    private function keepsLines(string $path): bool
    {
        return SubtitleSyncTaskOption::againstTheSpeech($this->taskOptions)
            && SpeechKeptLines::linesOf($this->planAdmission->lineOverrides($path)) !== null;
    }

    /**
     * A run a person starts on Automatic reads its files from the library database, as the other
     * subtitle tasks do, rather than walk the disk before it starts. A folder outside every
     * library is still walked, and a run that Bazarr or another trigger starts walks as before.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::DATABASE;
    }
}
