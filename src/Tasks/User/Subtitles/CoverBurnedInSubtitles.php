<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Cover\CoverAssWriter;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverFonts;
use App\MediaProcessing\Subtitles\Cover\CoverOutputName;
use App\MediaProcessing\Subtitles\Cover\CoverPreview;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions as Cover;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionSchemaProvider;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/**
 * Writes an ASS script of opaque boxes beside each SRT, so the boxes hide a subtitle burned
 * into the video.
 *
 * Each file is cleaned and fixed in memory with the Fix options, then given cover timing and
 * padded lines by {@see CoverPreview}, which a preview runs too. The script is
 * `<video stem>.<language>.ass` from {@see CoverOutputName}, installed through
 * {@see FileInstaller::installBeside()}, so a cover already there goes to the trash. A styled
 * subtitle at that name is not a cover, so the file is skipped and the subtitle stays. The
 * source SRT is never rewritten. With Keep Original Subtitle off it moves to the trash once
 * the script is in place.
 *
 * With Finished Output at Always Wait the script waits in Staged Files as a
 * {@see StagedFileRole::Beside} entry, which names the cover already at its name as it is then,
 * and with Keep Original Subtitle off the subtitle waits beside it as an archive entry, so no file
 * changes until Accept installs the script over that cover and sends the subtitle to the trash,
 * and Reject leaves every file as it was. Wait When Unsure installs every cover, because the task
 * has no measure of its own.
 *
 * Every option is read live, as {@see FixSubtitleFiles} explains.
 */
#[Task(
    key: '47b73511',
    label: 'Cover Burned-in Subtitles',
    writesFiles: true,
    schedulable: Schedulable::NeedsAJudgment,
    triggerable : Triggerable::NeedsAJudgment,
    description: 'An ASS file of opaque boxes is written beside each subtitle, so the boxes hide a subtitle burned into the video.',
    changeVerb: 'covered',
    icon: 'fa-paint-roller',
    category: 'subtitles',
    allowDuplicateWhileRunning: true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'cover',
    ]),
    defaults: [
        'include_extensions' => ['srt'],
        // Options change the cover a run writes, so a processed-file memory would keep an
        // earlier run's box in place.
        'skip_processed' => false,
        'update_version_tag' => false,
        ...self::DEFAULTS,
    ],
    // Sonarr and Radarr hand over the imported video path. Opting in expands a video target
    // to its adjacent sidecars, and include_extensions then selects them.
    resolvesSidecars: true,
    planClass: SubtitleFilePlan::class,
    builtInPresets: CoverBuiltInPresets::PRESETS,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    // A sidecar is named after its video, so a version tag stamped into it would break the
    // pairing.
    hiddenSharedOptions: ['update_version_tag'],
    takesFilesOut: true,
    removesFilesTitle: 'Puts the cover in place of the original subtitle file, which goes to the trash. This happens only while ' . NameMark::OPEN . 'Keep Original Subtitle' . NameMark::CLOSE . ' is off.',
    searchTerms: ['hardsub', 'hardcoded'],
)]
final class CoverBurnedInSubtitles extends AbstractBatchProcessor implements TaskOptionSchemaProvider
{
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    /** Every option's default: the shared Fix defaults, Advanced One-Line Reshape, then the cover. */
    #[SkipReason(when: 'The subtitle, cleaned and fixed when *Fix Subtitles First* is on, holds no cue with visible text.')]
    private const string NO_TEXT = 'The subtitle has no text to cover';

    #[SkipReason(when: 'The ASS file the cover would take the name of is a styled subtitle, not a cover an earlier run wrote. Both files stay as they are.', blocked: true)]
    private const string STYLED_AT_NAME = '{name} is a styled subtitle, not a cover';

    #[SkipReason(when: '*Keep Original Subtitle* is on, and the cover beside the subtitle is byte for byte the cover this run would write.')]
    private const string UP_TO_DATE = 'The cover is up to date';

    public const array DEFAULTS = [
        ...FixSubtitleFiles::FIX_DEFAULTS,
        ...CoverBuiltInPresets::STANDARD,
    ];

    /**
     * The cover's own options. Sizes are on the script's scale, which is
     * {@see CoverBoxStyle::SCRIPT_HEIGHT} high whatever the picture's size.
     *
     * @var list<array<string, mixed>>
     */
    public const array COVER_SCHEMA = [
        ['key' => Cover::START_EARLIER, 'type' => 'number', 'label' => 'Box Lead Time', 'unit' => 'ms', 'min' => 0, 'max' => Cover::TIMING_MAX_MS, 'heading' => 'Timing',
            'description' => 'Each box appears this long before its cue. A cue at the top of the screen moves by the same amount.'],
        ['key' => Cover::END_LATER, 'type' => 'number', 'label' => 'Box Hold Time', 'unit' => 'ms', 'min' => 0, 'max' => Cover::TIMING_MAX_MS, 'heading' => 'Timing',
            'description' => 'Each box stays this long after its cue, and never past the next box\'s start.'],
        ['key' => Cover::CLOSE_GAPS, 'type' => 'checkbox', 'label' => 'Close Box Gaps', 'heading' => 'Timing',
            'description' => 'A short gap between two boxes closes, so the box stays on screen between cues.'],
        ['key' => Cover::INCLUDE_TOP_LINES, 'type' => 'checkbox', 'label' => 'Extend Top Boxes', 'heading' => 'Timing', 'folded' => true,
            'description' => 'Boxes at the top of the screen also stay longer and close their gaps. When this is off, they only move earlier.'],
        ['key' => Cover::CLOSE_GAPS_UP_TO, 'type' => 'number', 'label' => 'Maximum Gap to Close', 'unit' => 'ms', 'min' => 0, 'max' => Cover::TIMING_MAX_MS, 'heading' => 'Timing', 'folded' => true,
            'description' => 'A gap this long or shorter closes, measured between the cues before ' . NameMark::OPEN . 'Box Lead Time' . NameMark::CLOSE . ' and ' . NameMark::OPEN . 'Box Hold Time' . NameMark::CLOSE . '.'],
        ['key' => Cover::GAP_LEFT, 'type' => 'number', 'label' => 'Remaining Box Gap', 'unit' => 'ms', 'min' => 0, 'max' => Cover::TIMING_MAX_MS, 'heading' => 'Timing', 'folded' => true,
            'description' => 'A closed gap, and a box cut short at the next start, leave this much time between two boxes.'],

        ['key' => Cover::LINE_PADDING, 'type' => 'checkbox', 'label' => 'Pad Box Text Lines', 'heading' => 'Text', 'folded' => true,
            'description' => 'Each line of text gets no-break spaces on both sides, so the box reaches past a burned-in line a little wider than the text.'],
        ['key' => Cover::PADDING_WIDTH, 'type' => 'number', 'label' => 'Line Padding Width', 'unit' => 'spaces', 'min' => 1, 'max' => Cover::PADDING_WIDTH_MAX, 'heading' => 'Text', 'folded' => true,
            'description' => 'The number of no-break spaces on each side of a line. Some fonts need two for an even box edge.'],

        ['key' => Cover::FONT, 'type' => 'text', 'label' => 'Font Name', 'heading' => 'Box', 'suggestions' => CoverFonts::SUGGESTIONS, 'folded' => true,
            'description' => 'The box text uses this font, which each player finds among its own fonts. Pick a suggestion or type a name of letters, digits, spaces, dots, dashes, and underscores.'],
        ['key' => Cover::FONT_SIZE, 'type' => 'number', 'label' => 'Font Size', 'unit' => 'of 288', 'min' => 1, 'max' => CoverBoxStyle::FONT_SIZE_MAX, 'step' => 0.5, 'heading' => 'Box',
            'description' => 'The text size on a scale where the picture is 288 high, so 20 is about 7 percent of the picture height on any video.'],
        ['key' => Cover::BOLD, 'type' => 'checkbox', 'label' => 'Use Bold Text', 'heading' => 'Box', 'folded' => true,
            'description' => 'The box text is bold, which widens the box a little.'],
        ['key' => Cover::BOX_PADDING, 'type' => 'number', 'label' => 'Box Padding', 'unit' => 'of 288', 'min' => 0, 'max' => CoverBoxStyle::BOX_PADDING_MAX, 'step' => 0.5, 'heading' => 'Box', 'folded' => true,
            'description' => 'The box reaches this far past the text on every side, on the same scale as ' . NameMark::OPEN . 'Font Size' . NameMark::CLOSE . '.'],
        ['key' => Cover::BOX_COLOR, 'type' => 'text', 'label' => 'Box Color', 'heading' => 'Box', 'folded' => true,
            'description' => 'The box is drawn in this color, written as #RRGGBB.'],
        ['key' => Cover::BOX_OPACITY, 'type' => 'number', 'label' => 'Box Opacity', 'unit' => '%', 'min' => 0, 'max' => 100, 'heading' => 'Box',
            'description' => 'At 100 the box hides the picture behind it. A lower value lets the picture through for a softer cover.'],
        ['key' => Cover::TEXT_COLOR, 'type' => 'text', 'label' => 'Text Color', 'heading' => 'Box', 'folded' => true,
            'description' => 'The text is drawn in this color, written as #RRGGBB.'],

        ['key' => Cover::BOTTOM_MARGIN, 'type' => 'number', 'label' => 'Bottom Margin', 'unit' => 'of 288', 'min' => 0, 'max' => CoverBoxStyle::SCRIPT_HEIGHT, 'heading' => 'Position',
            'description' => 'The box sits this far above the bottom of the picture, on the same scale as ' . NameMark::OPEN . 'Font Size' . NameMark::CLOSE . '.'],

        ['key' => Cover::KEEP_ORIGINAL, 'type' => 'checkbox', 'label' => 'Keep Original Subtitle', 'heading' => 'Output',
            'description' => 'The source subtitle stays beside the cover. When this is off, the source subtitle moves to the trash once the cover is written.'],

        ['key' => Cover::FIX_FIRST, 'type' => 'checkbox', 'label' => 'Fix Subtitles First', 'heading' => 'Fix First',
            'description' => 'Each subtitle is cleaned and fixed with the Fix options before it is covered. When this is off, a subtitle already fixed is covered as it is.'],
    ];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly CoverPreview $preview,
        private readonly CoverOutputName $outputName,
        private readonly SubtitleFilePlanAdmission $admission,
        private readonly TaskRunOptions $taskOptions,
        private readonly OutputTempPathProvider $tempPaths,
        private readonly FileTransfer $transfer,
        private readonly FileInstaller $installer,
        private readonly LongNamePolicy $longNamePolicy,
        private readonly TrashPathProvider $trashPaths,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The cover options, then the Fix options folded under headings that name the fix, so
     * the fold's Timing is never read as the cover's.
     */
    #[\Override]
    public static function taskOptionsSchema(): array
    {
        $fix = array_map(
            static fn(array $field): array => [...$field, 'heading' => 'Fix ' . $field['heading'], 'folded' => true],
            FixSubtitleFiles::OPTIONS_SCHEMA,
        );

        return [...self::COVER_SCHEMA, ...$fix];
    }

    /**
     * A box option the style line cannot hold refuses the run before any file, since every
     * file would fail on it.
     *
     * @return Result<null>
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        if (!Cover::style($this->options())->isValid()) {
            return Result::invalidArgumentFailure(
                NameMark::fromStars('A box option has a value the cover cannot write. *Font Name* takes letters, digits, spaces, dots, dashes, and underscores, and *Box Color* and *Text Color* are each written as #RRGGBB.'),
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /** @return Result<\App\Tasks\Batch\Results\ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $source = $taskRunFile->getRealPath();
        if (!is_file(WindowsLongPath::forPhp($source))) {
            return Result::fileNotFoundFailure("The subtitle is not a file\n" . $source)->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
        $refusal = $this->admission->refusal($source);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $source, LogCategory::forClass(self::class));
        }
        if ($this->admission->carriesLineChoices($source)) {
            return $this->lineChoiceSkip($source, LogCategory::forClass(self::class));
        }

        $options = $this->options();
        $fitted = $this->longNamePolicy->fit($this->outputName->pathFor($source), pairedSidecar: true)
            ->log($this->resultHandler, __METHOD__);
        // A name the Long Name Handling mode refuses skips the file in the batch processor, which
        // finds the refusal in the cause.
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure('Could not name the cover')->withCause($fitted);
        }
        $destination = $fitted->getValue();

        $text = SubtitleBytes::read($source);
        if (!is_string($text)) {
            return Result::fileSystemFailure("Could not read the subtitle\n" . $source)->withCategory(LogCategory::forClass(self::class));
        }
        $built = $this->preview->fromText($text, $source, $options)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return Result::commandFailure('Could not cover the subtitle')->withCause($built);
        }
        $cover = $built->getValue();
        if ($cover['refused'] === CoverPreview::NOTHING_TO_COVER) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_TEXT))->withCategory(LogCategory::forClass(self::class));
        }
        if ($cover['refused'] !== '') {
            return Result::unexpectedValueFailure('Refusing to write: the fix would leave an empty subtitle.')
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }

        $keepOriginal = Cover::keepOriginal($options);
        $existing = SubtitleBytes::read($destination);
        // One that cannot be read is not known to be a cover, so it is kept as a styled one is.
        if (($existing === false && is_file(WindowsLongPath::forPhp($destination))) || (is_string($existing) && !CoverAssWriter::isCover($existing))) {
            return ItemResult::skipped(TaskSkip::of(self::STYLED_AT_NAME, name: basename($destination)));
        }
        if ($existing === $cover['afterText'] && $keepOriginal) {
            return ItemResult::unchanged(TaskSkip::of(self::UP_TO_DATE))->withCategory(LogCategory::forClass(self::class));
        }

        // Asked before anything is written, so a subtitle the trash cannot take gets no cover.
        if (!$keepOriginal) {
            $planned = $this->trashPaths->planTrashFile($source, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return Result::fileSystemFailure('Could not choose the trash destination for the subtitle')->withCause($planned);
            }
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $events = substr_count($cover['afterText'], "\nDialogue: ");
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report($this->report($events, $cover['bridgedIndexes'], is_string($existing), true))->build());
        }

        if ($this->holdsOutput()) {
            return $this->stage($source, $destination, $cover['afterText'], $keepOriginal, $this->report($events, $cover['bridgedIndexes'], is_string($existing), false));
        }

        $installed = $this->install($taskRunFile, $source, $destination, $cover['afterText']);
        if ($installed->isFailure()) {
            return $installed;
        }
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()
            ->withOutput(new OutputFile($destination, OutputKind::AddIndependent))
            ->report($this->report($events, $cover['bridgedIndexes'], is_string($existing), false));
        if ($keepOriginal) {
            return Result::successWithObject($outcome->build());
        }

        $trashed = $this->trashSource($taskRunFile, $source);
        if ($trashed->isFailure()) {
            return Result::fileSystemFailure('The cover was written, and the subtitle could not move to the trash')->withCause($trashed);
        }
        $trashFile = $trashed->getValue();

        return Result::successWithObject($outcome->withOutput(new OutputFile($trashFile, OutputKind::Trash))->build());
    }

    /**
     * Move the source subtitle to the trash, recorded on the item so a restore finds it.
     *
     * The trash path comes from {@see TrashPathProvider} rather than `TrashFileMover`, whose
     * guard refuses any file under the folder a run targets. That guard keeps Move to Trash
     * from emptying a library, and a single sidecar never needs it.
     *
     * @return Result<string> The trash path.
     */
    private function trashSource(TaskRunFile $taskRunFile, string $source): Result
    {
        $trashFile = $this->trashPaths->getTrashFile($source, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($trashFile->isFailure()) {
            return Result::fileSystemFailure('Could not choose the trash destination for the subtitle')->withCause($trashFile);
        }
        $moved = $this->transfer->move($source, $trashFile->getValue(), TransferOptions::labeled('trash-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not move the subtitle to the trash')->withCause($moved);
        }
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPaths->toTrashRelative($trashFile->getValue()), originalPath: $source);

        return $trashFile;
    }

    /**
     * Writes the script to a temp file, which needs room for the script's own bytes, and holds it in
     * Staged Files beside the subtitle: the script
     * with the cover at its name as it is now, or none when the name is free, and with Keep Original
     * Subtitle off the subtitle with the trash path Accept sends it to. Nothing in the folder changes.
     *
     * @return Result<\App\Tasks\Batch\Results\ProcessOutcome>
     */
    private function stage(string $source, string $destination, string $script, bool $keepOriginal, FileReport $report): Result
    {
        $path = $this->tempPaths->forSource($source, 'ass', outputBytes: strlen($script))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not write the cover')->withCause($path);
        }
        $temp = $path->getValue();
        $written = $this->transfer->writeFile($temp, $script, TransferOptions::labeled('write-cover'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->tempPaths->release($temp);
            return Result::fileSystemFailure('Could not write the cover')->withCause($written);
        }
        $there = FileStamp::of($destination);
        $files = [new StagedFile($temp, $destination, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $there?->size, sourceMtime: $there?->mtime, sourceIdentity: $there?->identity, sourceEdges: StagedFile::edgesOf($there))];
        if (!$keepOriginal) {
            $trashFile = $this->trashPaths->getTrashFile($source, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($trashFile->isFailure()) {
                @unlink(WindowsLongPath::forPhp($temp));
                $this->tempPaths->release($temp);
                return Result::fileSystemFailure('Could not choose the trash destination for the subtitle')->withCause($trashFile);
            }
            $stamp = FileStamp::of($source);
            $files[] = new StagedFile($source, $trashFile->getValue(), StagedFileRole::Archive, OutputKind::Trash, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime, sourceIdentity: $stamp?->identity, sourceEdges: StagedFile::edgesOf($stamp));
        }

        return Result::successWithObject(ProcessOutcome::staged(...$files)->withReport($report));
    }

    /**
     * Write the script to a temp file and install it beside the subtitle.
     *
     * @return Result<null>
     */
    private function install(TaskRunFile $taskRunFile, string $source, string $destination, string $script): Result
    {
        $path = $this->tempPaths->forSource($source, 'ass', outputBytes: strlen($script))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not write the cover')->withCause($path);
        }
        $temp = $path->getValue();
        $installed = null;
        try {
            $written = $this->transfer->writeFile($temp, $script, TransferOptions::labeled('write-cover'))->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return Result::fileSystemFailure('Could not write the cover')->withCause($written);
            }
            $installed = $this->installer->installBeside($taskRunFile, $temp, $destination)->log($this->resultHandler, __METHOD__);
            if ($installed->isFailure()) {
                return Result::fileSystemFailure('Could not install the cover')->withCause($installed);
            }

            return Result::success();
        } finally {
            if ($installed === null || $installed->isFailure()) {
                if (is_file(WindowsLongPath::forPhp($temp))) {
                    @unlink(WindowsLongPath::forPhp($temp));
                }
                $this->tempPaths->release($temp);
            }
        }
    }

    /** @param list<int> $bridgedIndexes */
    private function report(int $events, array $bridgedIndexes, bool $replaced, bool $dryRun): FileReport
    {
        $report = FileReport::summary(($dryRun ? 'Would cover ' : 'Covered ') . CountFormatter::withNoun($events, 'cue', 'cues'));

        return $replaced ? $report->withDetail(FileReportDetail::text($dryRun ? 'Would replace the earlier cover' : 'Replaced the earlier cover')) : $report;
    }

    /**
     * The run's options over every default, so a missing Fix key takes the Advanced One-Line
     * Reshape value the task declares rather than the Fix task's own.
     *
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [...self::DEFAULTS, ...$this->taskOptions->all()];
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
