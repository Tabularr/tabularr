<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Conversion\ConvertPreview;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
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
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\RefusesPlannedLineChoices;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleFilePlanAdmission;

/** Converts an external subtitle to SRT or ASS beside its video. */
#[Task(
    key: 'a5f62764',
    label: 'Convert Subtitle Files',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It converts each file by one fixed rule, and ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' has no step that edits a conversion, so the output holds no choice a person could correct there.',
    ]),
    description: 'External subtitle files are converted to SRT or styled ASS.',
    changeVerb: 'converted',
    icon: 'fa-right-left',
    category: 'subtitles',
    defaults: [
        'include_extensions' => ['srt', 'ass', 'ssa', 'vtt'],
        // A file is skipped as not convertible when the run's target is its own format, and a
        // processed-file memory would then skip it again in a later run with another target.
        'skip_processed' => false,
        'target_format' => self::DEFAULT_TARGET_FORMAT,
        'keep_original' => self::DEFAULT_KEEP_ORIGINAL,
        'font' => self::DEFAULT_FONT,
        'size' => self::DEFAULT_SIZE,
        'text_color' => self::DEFAULT_TEXT_COLOR,
        'outline' => self::DEFAULT_OUTLINE,
        'shadow' => self::DEFAULT_SHADOW,
        'bottom_margin' => self::DEFAULT_BOTTOM_MARGIN,
        'update_version_tag' => false,
    ],
    // Required Extensions was srt, ass, and vtt before version 2, when the task converted SSA. A
    // preset or schedule saved before then holds that list because the Run Task panel saves every
    // value it shows, so it takes SSA too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 2, 'value' => ['srt', 'ass', 'vtt'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    // Sonarr and Radarr hand over the imported video path. Opting in expands a video target
    // to its adjacent sidecars, and include_extensions then selects them.
    resolvesSidecars: true,
    optionsSchema: [
        ['key' => 'target_format', 'type' => 'select', 'label' => 'Output Subtitle Format', 'description' => 'The subtitle is written in this format.', 'options' => [['value' => 'srt', 'label' => 'SRT'], ['value' => 'ass', 'label' => 'ASS']]],
        ['key' => 'keep_original', 'type' => 'checkbox', 'label' => 'Keep Original Subtitle', 'description' => 'The source subtitle stays beside the converted file. When this is off, the source subtitle moves to the trash.'],
        ['key' => 'font', 'type' => 'text', 'label' => 'Font Name', 'description' => 'ASS cues use this font.', 'heading' => 'ASS Style'],
        ['key' => 'size', 'type' => 'number', 'label' => 'Font Size', 'unit' => 'px', 'description' => 'ASS cues use this font size.', 'min' => 8, 'max' => 120, 'heading' => 'ASS Style'],
        ['key' => 'text_color', 'type' => 'text', 'label' => 'Text Color', 'description' => 'ASS cues use this text color, written as #RRGGBB.', 'heading' => 'ASS Style'],
        ['key' => 'outline', 'type' => 'number', 'label' => 'Outline Width', 'unit' => 'px', 'description' => 'ASS cues use this outline width.', 'min' => 0, 'max' => 20, 'step' => 0.1, 'heading' => 'ASS Style'],
        ['key' => 'shadow', 'type' => 'number', 'label' => 'Shadow Depth', 'unit' => 'px', 'description' => 'ASS cues use this shadow depth.', 'min' => 0, 'max' => 20, 'step' => 0.1, 'heading' => 'ASS Style'],
        ['key' => 'bottom_margin', 'type' => 'number', 'label' => 'Bottom Margin', 'unit' => 'px', 'description' => 'ASS cues use this bottom margin.', 'min' => 0, 'max' => 300, 'heading' => 'ASS Style'],
    ],
    planClass: SubtitleFilePlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    // A sidecar is named after its video, so a version tag stamped into it would break the
    // pairing. The `rename` default above keeps the library's version tag setting out, and
    // hiding the option keeps a run from turning it on.
    hiddenSharedOptions: ['update_version_tag'],
    takesFilesOut: true,
    removesFilesTitle: 'Puts the converted subtitle in place of the original subtitle file, which goes to the trash. With ' . NameMark::OPEN . 'Keep Original Subtitle' . NameMark::CLOSE . ' on, the original stays.',
)]
class ConvertSubtitles extends AbstractBatchProcessor
{
    use SkipsFilesOffThePlan;
    use RefusesPlannedLineChoices;

    public const string DEFAULT_TARGET_FORMAT = 'srt';
    public const bool DEFAULT_KEEP_ORIGINAL = false;
    public const string DEFAULT_FONT = 'Arial';
    public const int DEFAULT_SIZE = 52;
    public const string DEFAULT_TEXT_COLOR = '#FFFFFF';
    public const float DEFAULT_OUTLINE = 2.5;
    public const float DEFAULT_SHADOW = 1.0;
    public const int DEFAULT_BOTTOM_MARGIN = 40;

    #[SkipReason(when: 'The file and *Output Subtitle Format* are not one of the four pairs the task converts, ASS to SRT, SSA to SRT, VTT to SRT, and SRT to ASS. A file already in the target format is one.')]
    private const string NOT_CONVERTIBLE = '{from} cannot be converted to {to}';

    #[SkipReason(when: 'A file with the converted file\'s name, the subtitle\'s name with the target extension, is already beside it.', blocked: true)]
    private const string TARGET_EXISTS = 'The target subtitle already exists';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly ConvertPreview $preview,
        private readonly SubtitleFilePlanAdmission $admission,
        private readonly TaskRunOptions $taskOptions,
        private readonly OutputTempPathProvider $tempPaths,
        private readonly FileTransfer $transfer,
        private readonly FileInstaller $installer,
        private readonly LongNamePolicy $longNamePolicy,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $file): Result
    {
        $source = $file->getRealPath();
        $refusal = $this->admission->refusal($source);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $source, LogCategory::forClass(self::class));
        }
        if ($this->admission->carriesLineChoices($source)) {
            return $this->lineChoiceSkip($source, LogCategory::forClass(self::class));
        }
        $extension = strtolower(FileExtension::of($source));
        $target = strtolower(Cast::toString($this->taskOptions->get('target_format', self::DEFAULT_TARGET_FORMAT)));
        if (!ConvertPreview::converts($extension, $target)) {
            return ItemResult::unchanged(TaskSkip::of(self::NOT_CONVERTIBLE, from: strtoupper($extension), to: strtoupper($target)));
        }
        $destination = preg_replace('/\.[^.]+$/', '.' . $target, $source) ?? $source;
        if (file_exists(WindowsLongPath::forPhp($destination))) {
            return ItemResult::skippedFile(TaskSkip::of(self::TARGET_EXISTS), $source);
        }
        $keepOriginal = Cast::toBool($this->taskOptions->get('keep_original', self::DEFAULT_KEEP_ORIGINAL), self::DEFAULT_KEEP_ORIGINAL);
        $planned = ($keepOriginal
            ? $this->longNamePolicy->fit($destination, pairedSidecar: true)
            : $this->installer->planNewVersionPath($file, $target))
            ->log($this->resultHandler, __METHOD__);
        // A name the Long Name Handling mode refuses skips the file in the batch processor, which
        // finds the refusal in the cause.
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the converted subtitle')->withCause($planned);
        }

        $text = SubtitleBytes::read($source);
        if (!is_string($text)) {
            return Result::fileSystemFailure("Could not read the subtitle\n" . $source);
        }
        $converted = $this->preview->fromText($text, $source, $target, $this->styleOptions())
            ->log($this->resultHandler, __METHOD__);
        if ($converted->isFailure()) {
            return Result::commandFailure('Could not convert the subtitle')->withCause($converted);
        }

        $claim = $this->claimFileForMutation($file);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $report = FileReport::summary(($this->runOptions->isDryRun() ? 'Would convert ' : 'Converted ') . strtoupper($extension) . ' to ' . strtoupper($target));
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }

        $path = $this->tempPaths->forSource($source, $target, outputBytes: strlen($converted->getValue()['afterText']))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not write the converted subtitle')->withCause($path);
        }
        $temp = $path->getValue();
        $keepTemp = false;
        try {
            if (@file_put_contents(WindowsLongPath::forPhp($temp), $converted->getValue()['afterText']) === false) {
                return Result::fileSystemFailure('Could not write the converted subtitle');
            }
            if (!$keepOriginal) {
                $installed = $this->installer->installNewVersion($file, $temp, $target)->log($this->resultHandler, __METHOD__);
                if ($installed->isFailure()) {
                    return Result::fileSystemFailure('Could not install the converted subtitle')->withCause($installed);
                }
                $keepTemp = $file->holdsOutput();
                return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
            }
            if ($this->holdsOutput()) {
                $keepTemp = true;
                return Result::successWithObject(ProcessOutcome::staged(
                    new StagedFile($temp, $destination, StagedFileRole::Part, OutputKind::AddIndependent),
                )->withReport($report));
            }
            $placed = $this->transfer->move($temp, $destination, TransferOptions::labeled('convert-subtitle'))
                ->log($this->resultHandler, __METHOD__);
            if ($placed->isFailure()) {
                return Result::fileSystemFailure('Could not install the converted subtitle')->withCause($placed);
            }
            return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()
                ->withOutput(new OutputFile($destination, OutputKind::AddIndependent))
                ->report($report)->build());
        } finally {
            if (!$keepTemp) {
                if (is_file(WindowsLongPath::forPhp($temp))) {
                    @unlink(WindowsLongPath::forPhp($temp));
                }
                $this->tempPaths->release($temp);
            }
        }
    }

    /** @return array<string, mixed> */
    private function styleOptions(): array
    {
        return [
            'font' => $this->taskOptions->get('font', self::DEFAULT_FONT),
            'size' => $this->taskOptions->get('size', self::DEFAULT_SIZE),
            'text_color' => $this->taskOptions->get('text_color', self::DEFAULT_TEXT_COLOR),
            'outline' => $this->taskOptions->get('outline', self::DEFAULT_OUTLINE),
            'shadow' => $this->taskOptions->get('shadow', self::DEFAULT_SHADOW),
            'bottom_margin' => $this->taskOptions->get('bottom_margin', self::DEFAULT_BOTTOM_MARGIN),
        ];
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
