<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Fixing\CueLossGuard;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\SubFixerFileOutcome;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTuning;
use App\MediaProcessing\Subtitles\Fixing\WebVttWriteBack;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\ComparesPlannedFilesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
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
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * SubFixer as a first-class task, covering subtitle timing, line breaks, SDH placement, and
 * pacing.
 *
 * {@see SubFixerRunner::fixFile()} takes one file and returns the bytes as a value.
 * {@see SubFixerTaskOptionsMapper} maps the snake_case option keys onto the pipeline's flags.
 *
 * This task installs the file itself, and the pipeline writes nothing. The task trashes
 * the original and writes through the app's trash directory, as
 * {@see \App\MediaProcessing\Subtitles\SubtitlesWorkflow::cleanSubtitle()} does for a
 * sidecar. The archival stays here rather than moving to
 * `FileInstaller::installNewVersion()`, whose install can bump a `[CMvN]` marker and rename
 * the item. A sidecar `.srt` is named after its video, so tagging it would break that
 * pairing.
 *
 * The transition is still recorded, through {@see FileInstaller::recordInPlaceEdit()}. The
 * rename is what a sidecar must avoid, not the bookkeeping. Skipping the record entirely is
 * what made `OutputFileReconciler` mark every successful run `errored`: a task that reports
 * `changed` owes the orchestrator a fact about what happened to the file. `CleanSubtitleFiles`, the
 * sibling task, does the same for the same reason.
 *
 * Every option is read live and nothing is latched in the constructor.
 * `ContainerTaskInstantiator` resolves this class through `$container->get()`, which
 * memoizes, and one worker drains many jobs, so a constructor read would freeze the first
 * job's options for the life of the process. That defect was live in
 * `SplitMultiEpisodeFile`, where one job with Split Evenly When No Break Is Found on poisoned
 * every later job in the drain.
 */
#[Task(
    key                       : 'dca621c0',
    label                     : 'Fix Subtitle Files',
    writesFiles               : true,
    schedulable               : Schedulable::Yes,
    triggerable               : Triggerable::Yes,
    stagesOutput              : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'fix',
    ]),
    description               : 'Subtitle timing, line breaks, SDH placement, and pacing are fixed.',
    icon                      : 'fa-wand-magic-sparkles',
    category                  : 'subtitles',
    // The same reasoning as CleanSubtitleFiles. A Servarr webhook burst fires many runs for
    // different files at once, and same-path requests still serialize through the per-path
    // queue in TaskHandler::launch.
    allowDuplicateWhileRunning: true,
    defaults                  : [
        'include_extensions'   => ['srt', 'vtt'],
        'skip_processed' => false,
        ...self::FIX_DEFAULTS,
    ],
    // Required Extensions was srt alone before version 1. A preset or schedule saved before then
    // holds srt because the Run Task panel saves every value it shows, so it takes srt and vtt,
    // while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 1, 'value' => ['srt'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    // Sonarr and Radarr hand over the imported video path, which 'srt' rejects. Opting in
    // expands a video target to its adjacent sidecars, and include_extensions then selects them.
    resolvesSidecars          : true,
    // Edit Subtitles narrows a run to the files it selected, with the cues a person edited and
    // the changes a person left out. Fix takes no Keep or Remove choice, so a plan entry
    // carrying one is refused.
    planClass                 : SubtitleFilePlan::class,
    optionsSchema             : self::OPTIONS_SCHEMA,
    builtInPresets            : FixBuiltInPresets::FILES,
    mutatesFiles              : true,
    leavesDiscTreesWhole      : true,
    searchTerms: ['hearing impaired'],
)]
class FixSubtitleFiles extends AbstractBatchProcessor implements ClosingNoteInterface, ComparesPlannedFilesInterface, RunStartProcessorInterface
{
    use StartsRunFromTitles;
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    /**
     * The defaults of every fix option. Fix Embedded Subtitles declares the same, so a preset
     * or a preview means one thing for a sidecar and for an embedded track. Subtitle Cleaning
     * and Advertisements are off, because cleaning is what the Clean tasks are named for.
     */
    public const array FIX_DEFAULTS = [
        'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
        ...SubtitleCleaningOptions::CORRECTION_DEFAULTS,
        ...SubtitleCleaningOptions::ADVERTISEMENT_DEFAULTS,
        SubtitleCleaningOptions::ADVERTISEMENTS => false,
        ...SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS,
        ...SubFixerTaskOptionsMapper::CLEANING_DEFAULTS,
        ...SubFixerTaskOptionsMapper::TASK_DEFAULTS,
        ...SubFixerTuning::DEFAULTS,
    ];

    /**
     * The fix options, shared with Fix Embedded Subtitles so the two panels cannot drift.
     *
     * @var list<array<string, mixed>>
     */
    public const array OPTIONS_SCHEMA = [
        // 'type' is required rather than optional with a default. The picker reads
        // String(f.type || "text"), so a checkbox that omits it renders as a text box.
        // Switches pair two to a line in schema order, so the order within a heading
        // decides which switches share a line.
        //
        // The switches most runs choose between stay open, and the rest fold.
        // CoverBurnedInSubtitles folds every one of these fields.

        // This is a mode rather than a feature. When it is on, SrtFile::process() runs
        // MergeRepeatingLines five times and skips every other plugin. The text rewrites
        // live in SrtFile::initLines() and still apply. The description has to say so,
        // because it otherwise reads as an addition.
        ['key'         => 'only_merge_duplicate', 'type' => 'checkbox', 'label' => 'Merge Duplicates Only',
            'description' => 'Only repeated lines are merged when ' . NameMark::OPEN . 'Merge Duplicate Cues' . NameMark::CLOSE . ' is on. Cleaning and text rewrites still apply; other fixes are skipped.',
            'heading'     => 'Mode', 'folded' => true, 'depends_on' => 'merge_repeating_lines'],
        // The master of every merge and split, which SubFixerOptions enforces and
        // SubFixerTaskOptionsMapper::MASTER_SWITCHES lists. ModifyTimes is not under it, so it
        // is not a timing switch.
        ['key'         => 'modify_lines', 'type' => 'checkbox', 'label' => 'Merge and Split Cues',
            'description' => 'When this is on, the merge and split options below can run, and a cue with no words, such as a lone note sign, is removed. When it is off, no cue is merged or split, and only a cue left with no text at all is removed.',
            'heading'     => 'Mode'],

        // When this is off, the task never runs the cleaner, so it is the master of every
        // cleaning field.
        ['key'         => 'clean_first', 'type' => 'checkbox', 'label' => 'Subtitle Cleaning',
            'description' => 'Each subtitle is also cleaned as ' . NameMark::OPEN . 'Clean Subtitle Files' . NameMark::CLOSE . ' cleans it, before any fix runs, which repairs broken text and, with Advertisements on, removes ads. When this is off, no subtitle is cleaned.',
            'heading'     => 'Cleaning', 'folded' => true],
        // The gate belongs to that in-process Clean Subtitle Files run alone. Fixing timing and
        // formatting is language-neutral, and a non-English subtitle is still fixed.
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Cleaning', 'folded' => true, 'depends_on' => SubtitleCleaningTaskOption::FIX_MASTER],
        ...SubtitleCleaningTaskOption::FIX_CORRECTION_FIELDS,
        ...SubtitleCleaningTaskOption::FIX_REGEX_CATEGORY_FIELDS,

        ['key'         => 'merge_too_fast', 'type' => 'checkbox', 'label' => 'Merge Fast Cues',
            'description' => 'Nearby lines that read too fast may be merged to give their text more time. Sentence endings and dialogue markers help avoid merging different speakers.',
            'heading'     => 'Merging', 'depends_on' => 'modify_lines'],
        ['key'         => 'merge_repeating_lines', 'type' => 'checkbox', 'label' => 'Merge Duplicate Cues',
            'description' => 'Nearby repeated cues can become one longer cue. ' . NameMark::OPEN . 'Merge Duplicates Only' . NameMark::CLOSE . ' works only while this is on.',
            'heading'     => 'Merging', 'depends_on' => 'modify_lines'],
        ['key'         => 'merge_overlapping', 'type' => 'checkbox', 'label' => 'Merge Overlapping Cues',
            'description' => 'Overlapping dialogue lines are merged, with speaker dashes kept where needed. Lyrics, sound descriptions, and notes are left alone.',
            'heading'     => 'Merging', 'depends_on' => 'modify_lines'],

        ['key'         => 'break_long_lines', 'type' => 'checkbox', 'label' => 'Wrap Long Lines',
            'description' => 'Long or uneven lines are wrapped at a natural break. The lines of a subtitle may be rebalanced unless ' . NameMark::OPEN . 'Keep Line Breaks' . NameMark::CLOSE . ' is on.',
            'heading'     => 'Wrapping'],
        ['key'         => 'keep_line_breaks', 'type' => 'checkbox', 'label' => 'Keep Line Breaks',
            'description' => 'A subtitle keeps its lines as written while each fits the ' . NameMark::OPEN . 'Wrap Length Threshold' . NameMark::CLOSE . '. A longer line is still wrapped.',
            'heading'     => 'Wrapping', 'folded' => true, 'depends_on' => 'break_long_lines'],
        ['key'         => 'join_short_lines', 'type' => 'checkbox', 'label' => 'Unwrap Short Lines',
            'description' => 'Short cues on several rows are joined unless the break separates dialogue, sound descriptions, or episode labels.',
            'heading'     => 'Wrapping', 'folded' => true],
        ['key'         => 'join_dialogue', 'type' => 'checkbox', 'label' => 'Join Dialogue Rows',
            'description' => 'A short two-speaker cue is joined onto one row, so it covers a subtitle burned into the video. It works only when ' . NameMark::OPEN . 'Unwrap Short Lines' . NameMark::CLOSE . ' is on.',
            'heading'     => 'Wrapping', 'folded' => true, 'depends_on' => 'join_short_lines'],

        ['key'         => 'split_long_lines', 'type' => 'checkbox', 'label' => 'Split Long Cues',
            'description' => 'Long lines can become successive cues at a suitable text break. Very fast lines usually stay together unless they are exceptionally long.',
            'heading'     => 'Splitting', 'folded' => true, 'depends_on' => 'modify_lines'],
        ['key'         => 'split_music_lines', 'type' => 'checkbox', 'label' => 'Separate Lyrics',
            'description' => 'Lyrics sharing a cue with dialogue move to a cue of their own, in italics between notes.',
            'heading'     => 'Splitting', 'folded' => true, 'depends_on' => 'modify_lines'],
        ['key'         => 'split_sdh_lines', 'type' => 'checkbox', 'label' => 'Separate SDH Cues',
            'description' => 'A sound description sharing a cue with dialogue moves to a cue of its own.',
            'heading'     => 'Splitting', 'folded' => true, 'depends_on' => 'modify_lines'],

        ['key'         => 'move_sdh_up', 'type' => 'checkbox', 'label' => 'Move SDH to Top',
            'description' => 'Sound descriptions such as [DOOR SLAMS] are shown at the top of the screen when they would crowd the dialogue.',
            'heading'     => 'Placement', 'folded' => true],
        ['key'         => 'move_lyrics_up', 'type' => 'checkbox', 'label' => 'Move Lyrics to Top',
            'description' => 'Lyrics are shown at the top of the screen when they would crowd the dialogue.',
            'heading'     => 'Placement', 'folded' => true],
        ['key'         => 'bring_uncrowded_down', 'type' => 'checkbox', 'label' => 'Lower Uncrowded Cues',
            'description' => 'A line at the top of the screen returns to the bottom when nothing else is shown with it.',
            'heading'     => 'Placement', 'folded' => true],
        // RepairTiming and RepairOverlappingLyrics, which move only what is plainly a mistake.
        ['key'         => 'repair_timing', 'type' => 'checkbox', 'label' => 'Repair Timing Mistakes',
            'description' => 'Cues out of order are put in order, a cue whose end is not after its start gets an end, and a cue that runs into the next one at the same place on the screen ends where the next one starts. An overlap that shows two cues at once on purpose, such as a sign above the dialogue, stays.',
            'heading'     => 'Timing'],
        ['key'         => 'extend_short_lines', 'type' => 'checkbox', 'label' => 'Extend Short Cues',
            'description' => 'Short cues stay on screen longer when there is room before the next cue. The option is off by default, because it moves the end of a cue.',
            'heading'     => 'Timing'],

        // The numeric tunables, folded under the headings of the fixes they tune.
        ...SubFixerTuning::SCHEMA,
        ['key'         => 'shorten_long_duration', 'type' => 'checkbox', 'label' => 'Limit Cue Duration',
            'description' => 'A line shown longer than the maximum cue duration is cut to it, and lyrics to the maximum lyrics duration.',
            'heading'     => 'Timing', 'folded' => true],

        // The two sets of the text rules in SrtFile::initLines() and CueTextTransformer, each
        // rule under one of them. The first changes no correct text, so a subtitle from a disc
        // or a streaming service passes through it unchanged, and FixRuleTierTest holds it so.
        ['key'         => 'normalize_text', 'type' => 'checkbox', 'label' => 'Repair Text Errors',
            'description' => 'Mistakes that no correct subtitle holds are repaired: characters that a wrong encoding broke, escape codes such as &amp; and \N, italic tags that are never closed or are empty, and letters that OCR misread in English, French, Swedish, or Spanish, such as l\'m for I\'m, yOu for you, Dont for Don\'t, and lci for Ici. In French text it also restores a lost cedilla, such as Ca va for Ça va, whether OCR misread it or a person typed it without one. A subtitle from a disc or a streaming service stays as it is.',
            'heading'     => 'Text Rewrites'],
        ['key'         => 'restyle_text', 'type' => 'checkbox', 'label' => 'Restyle Punctuation and Capitals',
            'description' => 'The punctuation, quotation marks, capital letters, dialogue dashes, and spacing of every cue are rewritten into one style, which suits a subtitle read from images or written by fans. It also changes correct text, such as the curly quotation marks of a streaming service, the small letters of a sound description, and a sentence that continues from the cue before, so it is off by default.',
            'heading'     => 'Text Rewrites'],
        ['key'         => 'parenthesis_to_sdh', 'type' => 'checkbox', 'label' => 'Treat Parentheses as SDH',
            'description' => 'A line wholly in parentheses, such as (CRYING), becomes [CRYING].',
            'heading'     => 'Text Rewrites', 'folded' => true],
        ['key'         => 'italics_to_sdh', 'type' => 'checkbox', 'label' => 'Treat Italics as SDH',
            'description' => 'Every italic span becomes a bracketed sound description. Italics also mark off-screen speech, so this suits only subtitles that use them for sounds.',
            'heading'     => 'Text Rewrites', 'folded' => true],
        // SrtFile::initLines() removes the notes before the parenthesis-to-SDH rewrite runs,
        // so the two switches combine. TranslatorNoteRemovalTest pins that order.
        ['key'         => 'remove_translator_notes', 'type' => 'checkbox', 'label' => 'Remove Translator Notes',
            'description' => 'Notes in parentheses that begin with T/N, such as (T/N: a pun), are removed. Removal runs before ' . NameMark::OPEN . 'Treat Parentheses as SDH' . NameMark::CLOSE . ', so the two combine.',
            'heading'     => 'Text Rewrites', 'folded' => true],
        ['key'         => 'remove_chinese_characters', 'type' => 'checkbox', 'label' => 'Remove Chinese Characters',
            'description' => 'Chinese characters are deleted from every line. Japanese kanji share the script and are deleted too.',
            'heading'     => 'Text Rewrites', 'folded' => true],
        ['key'         => 'equals_to_notes', 'type' => 'checkbox', 'label' => 'Convert Equals-Sign Lyrics',
            'description' => 'A line between equals signs, such as = la la =, becomes lyrics between notes.',
            'heading'     => 'Text Rewrites', 'folded' => true],
        ['key'         => 'other_lyric_markers', 'type' => 'checkbox', 'label' => 'Convert Symbol Lyric Markers',
            'description' => 'Lines marked with #, *, ¶, or ~ become lyrics with musical notes. Some subtitles from a disc mark a song with asterisks on purpose, so the option is off by default.',
            'heading'     => 'Text Rewrites', 'folded' => true],
    ];

    #[SkipReason(when: 'The subtitle, cleaned and fixed with the options of the run, keeps every cue in the same order with the same times and text, even when the fixer would write other line endings.')]
    private const string NEEDS_NO_FIX = 'The subtitle needs no fix';

    #[SkipReason(when: 'The file is empty, or its text has no cue, so there is nothing to fix.')]
    private const string NO_SUBTITLES = 'The file holds no subtitles';

    #[SkipReason(when: 'The subtitle is neither an SRT nor a WebVTT file, such as an ASS file added to *Required Extensions*, and the fix works on those two alone. *Convert Subtitle Files* makes an SRT file of it.')]
    private const string NOT_SRT_OR_WEBVTT = '*Fix Subtitle Files* works on SRT and WebVTT files, so the {format} file was left as it is. *Convert Subtitle Files* makes an SRT file of it';

    public function __construct(
        Config                             $config,
        LoggerInterface                    $logger,
        ResultHandler                      $resultHandler,
        private readonly TaskRunFileFactory           $taskRunFileFactory,
        private readonly SubFixerRunner             $subFixerRunner,
        private readonly SubFixerTaskOptionsMapper  $optionsMapper,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly FileInstaller     $fileInstaller,
        private readonly TrashPathProvider $trashPathProvider,
        private readonly FileTransfer      $fileTransfer,
        private readonly OutputTempPathProvider $outputTempPathProvider,
        private readonly SubtitleCleaner   $subtitleCleaner,
        private readonly SubtitleFilePlanAdmission $planAdmission,
        private readonly HardLinkGuard     $hardLinkGuard,
        private readonly FixPreview        $fixPreview,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Forgets the files the run before left because they changed. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->forgetChangedFiles();
    }

    /** Names the files the run left because they changed after Edit Subtitles read them. */
    #[\Override]
    public function closingNote(): string
    {
        return $this->changedFilesNote();
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($realPath), LogChannel::SUBFIXER);

        // This runs before anything touches the file. Every file call of this task suppresses
        // its warning, because the worker and the command line end the process on one.
        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            return Result::fileNotFoundFailure("The subtitle is not a file\n" . LogText::path($realPath))->withCategory(LogChannel::SUBFIXER)
                ->log($this->resultHandler, __METHOD__);
        }

        $format = SubtitleFormat::fromExtension(FileExtension::of($realPath));
        if ($format !== SubtitleFormat::Srt && $format !== SubtitleFormat::WebVtt) {
            $name = $format === SubtitleFormat::Other ? strtoupper(FileExtension::of($realPath)) : $format->label();

            return ItemResult::skippedReason(TaskSkip::of(self::NOT_SRT_OR_WEBVTT, format: $name === '' ? 'subtitle' : $name))->withCategory(LogChannel::SUBFIXER);
        }

        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogChannel::SUBFIXER);
        }
        if ($this->planAdmission->carriesLineChoices($realPath)) {
            return $this->lineChoiceSkip($realPath, LogChannel::SUBFIXER);
        }

        // A file that cannot be read is left to the fix below, which reports why.
        $noCue = SubtitleBytes::holdsNoCue($realPath);
        if ($noCue->isSuccess() && $noCue->getValue()) {
            return ItemResult::skippedReason(TaskSkip::of(self::NO_SUBTITLES))->withCategory(LogChannel::SUBFIXER);
        }

        // Read live, as the class docblock explains.
        $taskOptions = $this->taskRunOptions->all();

        // The install rewrites the subtitle in place, and whether it runs is decided inside
        // the cleaner and the fixer, so the claim comes before either runs. A dry run never
        // claims, because the helper is a no-op there.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $changed = $this->changedOnceHeld($this->planAdmission, $realPath, LogChannel::SUBFIXER);
        if ($changed !== null) {
            return $changed;
        }

        $pathResult = $this->outputTempPathProvider->forSource($realPath)->log($this->resultHandler, __METHOD__);
        if ($pathResult->isFailure()) {
            return Result::fileSystemFailure('Could not stage the subtitle')->withCause($pathResult);
        }
        $tempPath = $pathResult->getValue();
        $keepTemp = false;
        // The SRT copy of a WebVTT file's cues, which lies beside the output and is released only after
        // the output is written, because the provider takes the folder away when nothing it gave out
        // there is left in it.
        $workPath = null;

        try {
            $before = SubtitleBytes::load($realPath)->log($this->resultHandler, __METHOD__);
            if ($before->isFailure()) {
                return Result::fileSystemFailure('Could not read the subtitle')->withCause($before);
            }
            $webVtt = $format === SubtitleFormat::WebVtt ? WebVttWriteBack::of(SubtitleLayout::asUtf8($before->getValue()), true) : null;
            $holds = $this->planAdmission->holds($realPath);
            if ($holds->isEmpty()) {
                if ($webVtt !== null) {
                    $work = $this->outputTempPathProvider->forSource($realPath, 'srt')->log($this->resultHandler, __METHOD__);
                    if ($work->isFailure()) {
                        return Result::fileSystemFailure('Could not stage the subtitle')->withCause($work);
                    }
                    $workPath = $work->getValue();
                }
                $fixed = $this->fixWorkingCopy($realPath, $tempPath, $taskOptions, $webVtt, $workPath);
                if ($fixed->isFailure()) {
                    return Result::commandFailure('Could not fix the subtitle')->withCause($fixed);
                }
                ['outcome' => $outcome, 'cleanedFile' => $cleanedFile] = $fixed->getValue();
                // The fixed text keeps the original's encoding, byte order mark, and line endings, which the fix
                // does not repair, and a WebVTT file stays one. A fix that keeps every cue as it was
                // leaves the file as it is.
                $srtText = SubtitleLayout::of($before->getValue())->bytesFor($webVtt?->withCues($outcome->srtText) ?? $outcome->srtText);
                $unchanged = $srtText === $before->getValue() || ($cleanedFile === null && $outcome->provenance->changesNoCue($before->getValue()));
                $report = fn(bool $dryRun = false): FileReport => $this->fixedReport($cleanedFile, $outcome->reportSections, $dryRun);
                $thresholdRemovals = $cleanedFile === null ? [] : array_map(ThresholdRemovalWords::entry(...), $cleanedFile->getCleanerData()->getThresholdRemovals());
            } else {
                $held = $this->fixHolding($realPath, $before->getValue(), $taskOptions, $holds, $webVtt);
                if ($held->isFailure()) {
                    return Result::commandFailure('Could not fix the subtitle')->withCause($held);
                }
                ['srtText' => $srtText, 'unchanged' => $unchanged, 'thresholdRemovals' => $thresholdRemovals] = $held->getValue();
                $report = static fn(bool $dryRun = false): FileReport => FileReport::summary($dryRun ? 'Would fix the subtitle' : 'Fixed the subtitle');
            }
            if ($unchanged) {
                return ItemResult::unchanged(TaskSkip::of(self::NEEDS_NO_FIX))->withCategory(LogChannel::SUBFIXER);
            }

            // Wait When Unsure holds a fix whose clean removed a cue at exactly the Removal Score
            // Threshold, as Clean Subtitle Files holds such a clean, so the same cleaner holds the
            // same cue whichever task ran it.
            $reviewReason = $this->runOptions->isDryRun() ? null : $this->holdWhenUnsure(
                $taskRunFile,
                ThresholdRemovalWords::clause($thresholdRemovals, $this->optionsMapper->cleaningOptions($taskOptions)->purgeThreshold),
                'the fixed subtitle waits',
            );
            $waits = $this->holdsOutput() || $reviewReason !== null;

            // The install writes over the subtitle where it stands, so the hard link policy
            // runs first. A staged copy replaces the file later and leaves its links alone.
            if (!$waits) {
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
                return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                    ->report($report(true))->build());
            }
            if (!$waits) {
                $installResult = $this->install($taskRunFile, $realPath, $srtText);
                if ($installResult->isFailure()) {
                    return Result::fileSystemFailure('Could not install the fixed subtitle')->withCause($installResult);
                }

                return Result::successWithObject(
                    (new ProcessOutcomeBuilder())
                        ->markChanged()
                        // The run's media manager and media server checkboxes decide whether this is sent.
                        ->markNeedsUpdate()
                        ->report($report())
                        ->build(),
                );
            }

            if (@file_put_contents(WindowsLongPath::forPhp($tempPath), $srtText) === false) {
                return Result::fileSystemFailure("Could not write the staged subtitle\n" . LogText::path($tempPath))
                    ->withCategory(LogChannel::SUBFIXER);
            }
            $keepTemp = true;

            $staged = ProcessOutcome::staged(new StagedFile($tempPath, $realPath, StagedFileRole::InPlace))->withReport($report());

            return Result::successWithObject($reviewReason === null ? $staged : $staged->needingALook($reviewReason));
        } finally {
            if ($workPath !== null) {
                if (is_file(WindowsLongPath::forPhp($workPath))) {
                    @unlink(WindowsLongPath::forPhp($workPath));
                }
                $this->outputTempPathProvider->release($workPath);
            }
            if (!$keepTemp) {
                if (is_file(WindowsLongPath::forPhp($tempPath))) {
                    @unlink(WindowsLongPath::forPhp($tempPath));
                }
                $this->outputTempPathProvider->release($tempPath);
            }
        }
    }

    /**
     * Clean and fix a copy of the subtitle, so a refusal leaves the source as it was.
     *
     * Both paths run through here. The installed path then writes the text over the source,
     * and the staged path keeps the copy for review. The language gate reads the source's
     * name, because the copy's name in `.tmp/` carries no language. {@see CueLossGuard} refuses
     * a result that keeps no cue, or less than half of a longer source, here and in the preview.
     *
     * A WebVTT file is cleaned and fixed as an SRT copy of its cues at `$workPath`, which
     * {@see WebVttWriteBack} writes and the caller writes back as WebVTT, because the cleaner and the
     * fixer read SRT. The caller deletes and releases that copy.
     *
     * @param array<string, mixed> $taskOptions
     * @return Result<array{outcome: SubFixerFileOutcome, cleanedFile: ?SubtitleFile}>
     */
    private function fixWorkingCopy(string $realPath, string $tempPath, array $taskOptions, ?WebVttWriteBack $webVtt, ?string $workPath): Result
    {
        if ($webVtt === null || $workPath === null) {
            $copied = $this->fileTransfer->copy($realPath, $tempPath, TransferOptions::labeled('stage-subtitle'))
                ->log($this->resultHandler, __METHOD__);
            if ($copied->isFailure()) {
                return Result::fileSystemFailure('Could not stage the subtitle')->withCause($copied);
            }

            return $this->fixCopy($realPath, $tempPath, $taskOptions);
        }
        if (@file_put_contents(WindowsLongPath::forPhp($workPath), $webVtt->cuesAsSrt()) === false) {
            return Result::fileSystemFailure("Could not write the working subtitle\n" . LogText::path($workPath))->withCategory(LogChannel::SUBFIXER);
        }

        return $this->fixCopy($realPath, $workPath, $taskOptions);
    }

    /**
     * Clean and fix the working copy at `$tempPath`.
     *
     * @param array<string, mixed> $taskOptions
     * @return Result<array{outcome: SubFixerFileOutcome, cleanedFile: ?SubtitleFile}>
     */
    private function fixCopy(string $realPath, string $tempPath, array $taskOptions): Result
    {

        $cleanedFile = null;
        $originalCues = 0;
        if ($this->optionsMapper->cleansFirst($taskOptions)) {
            $cleaningOptions = $this->optionsMapper->cleaningOptions($taskOptions);
            $originalSubtitle = $this->taskRunFileFactory->createSubtitleFile($realPath);
            $languageSkip = $this->subtitleCleaner->languageSkipResult($originalSubtitle, $cleaningOptions);
            if ($languageSkip === null) {
                $subtitleFile = $this->taskRunFileFactory->createSubtitleFile($tempPath);
                $cleanResult = $this->subtitleCleaner->cleanSubtitle(
                    $subtitleFile,
                    $cleaningOptions->withoutLanguageGate(),
                )->log($this->resultHandler, __METHOD__);
                if ($cleanResult->isFailure()) {
                    return Result::commandFailure('Could not clean the subtitle')
                        ->withCategory(LogChannel::SUBFIXER)->withCause($cleanResult);
                }
                $cleanedFile = $cleanResult->isSuccess() || $subtitleFile->hasSubstantiveChange() ? $subtitleFile : null;
                $originalCues = count($subtitleFile->getOriginalLines());
                if ($cleanResult->isDryRunNoOp() && $cleanedFile !== null
                    && @file_put_contents(WindowsLongPath::forPhp($tempPath), $cleanedFile->getContents()) === false) {
                    return Result::fileSystemFailure("Could not write the working subtitle\n" . LogText::path($tempPath));
                }
            }
        }

        // The fixer reads the cleaned copy, and its lost music notes are told by the cues before
        // the clean, because the clean turns a lyric between # signs into one between notes. The
        // copy's name holds a unique segment where the language was, so the fixer reads the
        // subtitle's own name for the language of its OCR repairs where the text cannot tell it.
        $originalLines = $cleanedFile?->getOriginalLines() ?? [];
        $textBeforeClean = $originalLines === [] ? null : implode("\n", array_map(static fn(SubtitleLine $line): string => $line->getText(), $originalLines));
        $fixResult = $this->subFixerRunner->fixFile($tempPath, $this->optionsMapper->map($taskOptions), $textBeforeClean, $realPath)
            ->log($this->resultHandler, __METHOD__);
        if ($fixResult->isFailure()) {
            return Result::commandFailure('Could not fix the subtitle')->withCause($fixResult);
        }
        $outcome = $fixResult->getValue();
        $this->logReport($outcome->reportSections);

        // The source's cues are counted before the clean as well as after it, so a clean that
        // collapses the file is refused as a fix that does is. A task that wrote one cue of
        // hundreds over a good subtitle would be worse than one that did nothing.
        $inputCues = max($originalCues, count($outcome->provenance->sourceCues));
        $refusal = CueLossGuard::refusal($inputCues, $outcome->newTotalLines);
        if ($refusal !== null) {
            return Result::unexpectedValueFailure("Refusing to write the fixed subtitle
" . $refusal)
                ->withCategory(LogChannel::SUBFIXER)->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray(['outcome' => $outcome, 'cleanedFile' => $cleanedFile]);
    }

    /**
     * Clean and fix the subtitle with the cues a person settled by hand held out of the run, through
     * the preview Edit Subtitles showed, so the file gets the bytes the person approved. The language
     * gate reads the source's name, as the working copy's run does, and {@see CueLossGuard} refuses a
     * result that keeps too few cues, as there.
     *
     * @param array<string, mixed> $taskOptions
     * @return Result<array{srtText: string, unchanged: bool, thresholdRemovals: list<array{at: float, text: string, track: string}>}>
     */
    private function fixHolding(string $realPath, string $source, array $taskOptions, CueHolds $holds, ?WebVttWriteBack $webVtt): Result
    {
        // The preview reads a WebVTT file as this task does, through the SRT copy of its cues.
        $preview = $this->fixPreview->fromText($source, $realPath, $taskOptions, false, $holds)->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            return Result::commandFailure('Could not fix the subtitle')->withCause($preview);
        }
        $fix = $preview->getValue();
        if ($fix['refused'] !== '') {
            return Result::unexpectedValueFailure("Refusing to write the fixed subtitle\n" . $fix['refused'])
                ->withCategory(LogChannel::SUBFIXER)->log($this->resultHandler, __METHOD__);
        }
        $srtText = SubtitleLayout::of($source)->bytesFor($webVtt?->withCues($fix['srtText']) ?? $fix['srtText']);

        return Result::successWithArray(['srtText' => $srtText, 'unchanged' => !$fix['wouldWrite'] || $srtText === $source, 'thresholdRemovals' => $fix['thresholdRemovals']]);
    }

    /**
     * What the run did, for the task monitor: the cleaning report when the cleaner removed
     * anything, and the kinds of problem the fixer found as tags. The findings' bodies are
     * console output and stay in the per-file log.
     *
     * @param array<string, string> $sections
     */
    private function fixedReport(?SubtitleFile $cleanedFile, array $sections, bool $dryRun = false): FileReport
    {
        $report = $cleanedFile !== null
            ? SubtitleCleaningReport::of($cleanedFile, $dryRun)
            : FileReport::summary($dryRun ? 'Would fix the subtitle' : 'Fixed the subtitle');

        $findings = array_map(static fn(string $title): array => ['text' => $title], array_keys($sections));

        return $findings === [] ? $report : $report->withDetail(FileReportDetail::tags('Found', $findings, FileReportTagTone::Found));
    }

    /**
     * Archive the original into the app's trash dir, then give the file the fixed text under its own name.
     *
     * It mirrors the sidecar handling of
     * {@see \App\MediaProcessing\Subtitles\SubtitlesWorkflow::cleanSubtitle()}: the same
     * trash directory, the same `.ORIGINAL_` shape and the same `addTrashFile` accumulator,
     * which lands in `task_trash_copies`. A SubFixer run is therefore
     * restorable as a Clean Subtitle Files run is.
     *
     * @return Result<mixed>
     */
    private function install(TaskRunFile $taskRunFile, string $realPath, string $srtText): Result
    {
        // A file that refuses the write is left as it is, and no copy of it goes to the trash.
        $opens = $this->fileTransfer->opensForRewrite($realPath, TransferOptions::labeled('fix-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($opens->isFailure()) {
            return Result::fileSystemFailure('Could not write the fixed subtitle')->withCause($opens);
        }

        // This goes through TrashPathProvider rather than a hand-built path at the trash
        // root, so the backup lands in this task's subfolder under the file's own title
        // like everything else this app trashes. See
        // TrashPathProvider::getTrashVariantFile().
        //
        // It passes the same path twice, and this is the one caller for which that is
        // right. SubFixer rewrites a sidecar in place, so the file being backed up is the
        // library file that decides the folder. Every other caller holds an extracted temp
        // copy instead.
        //
        // A copy a stopped run left there with the same bytes and time is taken as this run's
        // own, so a run stopped between the copy and the swap leaves one copy and not two.
        // The room for the changed text and for the copy of the original is asked for before either is
        // written or a folder is made in the trash, so a full disk leaves the subtitle and the trash as
        // they were.
        $room = $this->fileTransfer->roomToReplaceContents($realPath, $srtText)->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not write the fixed subtitle')->withCause($room);
        }
        $trashFileResult = $this->trashPathProvider->getTrashVariantFileReusing($realPath, $realPath, 'ORIGINAL', TrashFolder::of(self::class), copy: OutputRoom::trashCopyOf($realPath));
        if ($trashFileResult->isFailure()) {
            return $trashFileResult->getFailureReason() === TrashFailure::NoRoom
                ? Result::fileSystemFailure('Could not write the fixed subtitle')->withCause($trashFileResult->log($this->resultHandler, __METHOD__))
                : Result::fileSystemFailure('Could not archive the original subtitle')->withCause($trashFileResult)->log($this->resultHandler, __METHOD__);
        }
        $trashFile = $trashFileResult->getValue()->path;
        $archived = $trashFileResult->getValue()->alreadyThere
            ? Result::success()
            : $this->fileTransfer->copy($realPath, $trashFile, TransferOptions::labeled('trash-original-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($archived->isFailure()) {
            return Result::fileSystemFailure(
                "Could not archive the original subtitle\n" . LogText::path($trashFile),
            )->withCause($archived)->withCategory(LogChannel::SUBFIXER)->log($this->resultHandler, __METHOD__);
        }
        // This stores the trash-relative path rather than the basename. Per-title
        // subfolders make a bare basename ambiguous, and the restore resolver prefers an
        // exact path.
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashFile), originalPath: $realPath);

        $written = $this->fileTransfer
            ->replaceContents($realPath, $srtText, TransferOptions::labeled('fix-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the fixed subtitle')->withCause($written);
        }

        $this->logger->info('"' . LogText::path($trashFile) . '"', ConsoleLabel::ORIGINAL_COPY);

        // The file was rewritten in place, and the orchestrator has to be told. Without
        // this the reconciler sees a `changed` item with no evidence and fails it. See the
        // class docblock.
        $recordResult = $this->fileInstaller->recordInPlaceEdit($taskRunFile, $trashFile)
            ->log($this->resultHandler, __METHOD__);
        if ($recordResult->isFailure()) {
            return Result::fileSystemFailure('Could not record the fixed subtitle')->withCause($recordResult);
        }

        return Result::success();
    }

    /**
     * Put the run's findings in the job's per-file log.
     *
     * This logs the report sections alone, and deliberately not `$outcome->console`, which
     * carries about 20 KB of unguarded `PREG_REPLACE` debug diffs per file. See
     * {@see \App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter::printPregReplace()}.
     * The sections are what a person reads.
     *
     * @param array<string, string> $sections Already filtered to the non-empty ones.
     */
    private function logReport(array $sections): void
    {
        foreach ($sections as $title => $body) {
            $this->logger->info(LogText::name($title) . ':' . PHP_EOL . trim($body), LogChannel::SUBFIXER);
        }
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
