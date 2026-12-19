<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Conversion\AssSrtTextConverter;
use App\MediaProcessing\Subtitles\Conversion\AssTagsKept;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFileInstall;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * Removes ASS overrides from sidecars, archiving each original before an in-place edit.
 *
 * The position tags `\an1` to `\an9` are kept by default, because Plex, Jellyfin, and most
 * players read them in an SRT file to place a cue, and a person may list other tags to keep.
 * The options are read live, as {@see FixSubtitleFiles} explains.
 */
#[Task(
    key: '49f1f2b8',
    label: 'Remove ASS Tags from SRT Files',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'Its rule for each tag is fixed, and ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' has no step that shows the tags it removed, so the output holds no choice a person could correct there.',
    ]),
    description: 'ASS tags in SRT files are translated to SRT formatting or removed, except the position tags and the tags the options keep. Overlapping positioned cues become one cue.',
    icon: 'fa-eraser',
    category: 'subtitles',
    allowDuplicateWhileRunning: true,
    defaults: [
        'include_extensions' => ['srt'],
        'skip_processed' => false,
        'check_file_use' => true,
        self::KEEP_POSITION_TAGS => true,
        self::TAGS_TO_KEEP => [],
    ],
    optionsSchema: [
        ['key' => self::KEEP_POSITION_TAGS, 'type' => 'checkbox', 'label' => 'Keep Position Tags', 'heading' => 'Tags',
            'description' => 'The position tags {\\an1} to {\\an9} stay in the subtitle, because Plex, Jellyfin, and most players read them in an SRT file to show a cue at the top or the middle of the screen.'],
        ['key' => self::TAGS_TO_KEEP, 'type' => 'tag-input', 'whole_values' => true, 'label' => 'Other Tags to Keep', 'heading' => 'Tags', 'folded' => true,
            'description' => 'These ASS tags also stay in the subtitle. A tag such as pos keeps every {\\pos(...)}, and a tag with its value such as fs20 keeps only that one. The drawing tag p cannot be kept.'],
    ],
    resolvesSidecars: true,
    planClass: SubtitleFilePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    notice: AssSrtReport::NOTICE_KEEPING_POSITIONS,
)]
class RemoveAssTagsFromSrtFiles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    #[SkipReason(when: 'The subtitle holds no ASS tag, or only tags the options keep, so it would come out as it is.')]
    private const string NO_ASS_TAGS = 'No ASS tags to remove';

    public const string KEEP_POSITION_TAGS = 'keep_position_tags';

    public const string TAGS_TO_KEEP = 'ass_tags_to_keep';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly AssSrtTextConverter $converter,
        private readonly HardLinkGuard $hardLinkGuard,
        private readonly SubtitleFileInstall $subtitleInstall,
        private readonly FileTransfer $fileTransfer,
        private readonly OutputTempPathProvider $outputTempPathProvider,
        private readonly SubtitleFilePlanAdmission $planAdmission,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** The tags this run keeps, read for each file, because one worker drains many runs. */
    private function keptTags(): AssTagsKept
    {
        $options = $this->taskRunOptions->all();
        $listed = $options[self::TAGS_TO_KEEP] ?? [];

        return new AssTagsKept(
            Cast::toBool($options[self::KEEP_POSITION_TAGS] ?? true, true),
            is_string($listed) ? [$listed] : (is_array($listed) ? array_values(array_filter($listed, is_string(...))) : []),
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $refusal = $this->planAdmission->refusal($path);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $path, LogCategory::forClass(self::class));
        }
        if ($this->planAdmission->carriesLineChoices($path)) {
            return $this->lineChoiceSkip($path, LogCategory::forClass(self::class));
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $read = SubtitleBytes::load($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::fileSystemFailure('Could not read the subtitle')->withCause($read);
        }
        $converted = $this->converter->convert($read->getValue(), $this->keptTags())->log($this->resultHandler, __METHOD__);
        if ($converted->isFailure()) {
            return Result::parsingFailure('Could not remove ASS tags')->withCause($converted);
        }
        $output = $converted->getValue();
        if (!$output->conversion->changed()) {
            return ItemResult::skipped(TaskSkip::of(self::NO_ASS_TAGS));
        }
        $report = AssSrtReport::of([$output->conversion], $this->runOptions->isDryRun());
        // A linked subtitle is written where it stands, so the hard link policy runs first. A
        // staged copy replaces the file later and leaves its links alone.
        if (!$this->holdsOutput()) {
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
        if ($this->holdsOutput()) {
            $tempResult = $this->outputTempPathProvider->forSource($path, 'srt', outputBytes: strlen($output->text))->log($this->resultHandler, __METHOD__);
            if ($tempResult->isFailure()) {
                return Result::fileSystemFailure('Could not stage the subtitle')->withCause($tempResult);
            }
            $temp = $tempResult->getValue();
            $written = $this->fileTransfer->writeFile($temp, $output->text, TransferOptions::labeled('stage-plain-srt'))
                ->log($this->resultHandler, __METHOD__);
            $this->outputTempPathProvider->release($temp);
            if ($written->isFailure()) {
                return Result::fileSystemFailure('Could not stage the subtitle')->withCause($written);
            }
            return Result::successWithObject(ProcessOutcome::staged(new StagedFile($temp, $path, StagedFileRole::InPlace))->withReport($report));
        }
        $installed = $this->subtitleInstall->install($taskRunFile, $output->text, 'plain-srt');
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the changed subtitle')->withCause($installed);
        }
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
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
