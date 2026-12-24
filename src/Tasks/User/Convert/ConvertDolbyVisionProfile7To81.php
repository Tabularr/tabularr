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
use App\Core\Utils\Cast;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;

/**
 * Rewrites a Dolby Vision profile 7 video as profile 8.1, which players that cannot play profile 7
 * as Dolby Vision, such as most streaming boxes and televisions, play as Dolby Vision. Every
 * picture is copied as it is, so nothing is encoded again.
 *
 * Profile 7 is the dual-layer Dolby Vision of UHD Blu-ray: an HDR10 base layer, an enhancement
 * layer, and the RPUs. dovi_tool rewrites each RPU for profile 8.1 and drops the enhancement layer,
 * as {@see DolbyVisionRewriter} says, so the output is the HDR10 base layer with Dolby Vision's
 * dynamic metadata. A minimal enhancement layer (MEL) holds nothing a player shows, so nothing is
 * lost with it. A full one (FEL) holds a residual picture that a player able to read it adds to
 * the base layer, and profile 8.1 has no place for it, so that detail is gone from the output,
 * which is why a file with a full enhancement layer is the one this task is unsure of, and its
 * output waits in Staged Files under Wait When Unsure, this task's own Finished Output.
 */
#[Task(
    key             : '56e572fc',
    label           : 'Convert Dolby Vision Profile 7 to 8.1',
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
        'reason' => 'It rewrites the Dolby Vision data for profile 8.1 and copies every picture as it is, so the output holds no choice a person could correct, and a full enhancement layer it drops is said under Wait When Unsure.',
    ]),
    description     : 'Videos with Dolby Vision profile 7, which many players cannot play as Dolby Vision, are rewritten as profile 8.1 without re-encoding the picture.',
    changeVerb      : 'converted',
    icon            : 'fa-palette',
    category        : 'convert',
    defaults        : [
        'include_extensions'     => ['mkv', 'mp4', 'm4v', 'mov'],
        'skip_processed'         => false,
        FinishedOutput::OPTION   => 'wait-when-unsure',
        'full_enhancement_layer' => self::FULL_LAYER_CONVERT,
    ],
    optionsSchema   : [
        [
            'key'         => 'full_enhancement_layer',
            'type'        => 'select',
            'label'       => 'Files with a Full Enhancement Layer',
            'description' => 'A full enhancement layer holds picture detail that profile 8.1 has no place for. ' . NameMark::OPEN . 'Convert Them' . NameMark::CLOSE . ' drops that detail, and ' . NameMark::OPEN . 'Skip Them' . NameMark::CLOSE . ' leaves those files as they are.',
            'options'     => [
                ['value' => self::FULL_LAYER_CONVERT, 'label' => 'Convert Them'],
                ['value' => self::FULL_LAYER_SKIP, 'label' => 'Skip Them'],
            ],
        ],
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    outputIsProcessed: true,
    requiredTools   : [ExternalTool::DoviTool, ExternalTool::Ffmpeg, ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MediaInfo],
    notice          : [
        'message' => 'The picture is copied without re-encoding. A full enhancement layer, which some UHD Blu-ray films carry, is dropped, because profile 8.1 cannot hold it.',
        'type'    => 'info',
    ],
    toolsFor        : [
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
    ],
    searchTerms: ['DV', 'P7', 'P8', 'FEL', 'MEL', 'dovi_tool'],
)]
class ConvertDolbyVisionProfile7To81 extends AbstractBatchProcessor
{
    public const string FULL_LAYER_CONVERT = 'convert';
    public const string FULL_LAYER_SKIP = 'skip';

    #[SkipReason(when: 'No video track of the file has Dolby Vision profile 7, as MediaInfo reads it.')]
    private const string NO_PROFILE_7 = 'No video track has Dolby Vision profile 7';

    #[SkipReason(when: 'The file is not an MKV, MP4, M4V, or MOV, the containers whose Dolby Vision configuration MediaInfo, FFmpeg, and mkvmerge all read.', blocked: true)]
    private const string OTHER_CONTAINER = 'Tabularr converts Dolby Vision only in MKV, MP4, M4V, and MOV files';

    #[SkipReason(when: '*Files with a Full Enhancement Layer* is *Skip Them*, and dovi_tool reads a full enhancement layer in the first frames.')]
    private const string FULL_LAYER_SKIPPED = 'It has a full enhancement layer, and *Files with a Full Enhancement Layer* is *Skip Them*';

    /** What Wait When Unsure says of a file whose full enhancement layer the conversion dropped. */
    private const string FULL_LAYER_DROPPED = 'the file had a full enhancement layer, whose picture detail profile 8.1 cannot hold';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediainfoService,
        private readonly DolbyVisionRewriter $rewriter,
        private readonly FileInstaller $fileInstaller,
        private readonly TaskRunOptions $taskRunOptions,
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
     * The videos with a stored video track of Dolby Vision profile 7, which MediaInfo spells
     * `dvhe.07`, in the track that holds the enhancement layer.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select(
            SqlFragment::raw("EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND mv.hdr_format_profile LIKE 'dvhe.07%')"),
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
        if ($stream === null || $stream->profile !== 7) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_PROFILE_7));
        }
        $container = DolbyVisionContainer::forExtension($taskRunFile->getExtension());
        if ($container === null) {
            return ItemResult::unchanged(TaskSkip::of(self::OTHER_CONTAINER));
        }

        $layers = $this->rewriter->readLayers($taskRunFile->getRealPath(), $stream)->log($this->resultHandler, __METHOD__);
        if ($layers->isFailure()) {
            return Result::commandFailure('Could not read the Dolby Vision data')->withCause($layers);
        }
        $full = $layers->getValue()->fullEnhancementLayer;
        if ($full && $this->fullLayerOption() === self::FULL_LAYER_SKIP) {
            return ItemResult::unchanged(TaskSkip::of(self::FULL_LAYER_SKIPPED));
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(self::report($full, true, null))->build(),
            );
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->logger->verbose('Converting Dolby Vision profile 7 to 8.1...');
        $written = $this->rewriter->convertToProfile81($taskRunFile->getRealPath(), $container, $stream)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::commandFailure('Could not convert the Dolby Vision data')->withCause($written);
        }
        $output = $written->getValue();
        // The whole file is read now, so its own RPUs settle whether the layer was full.
        $full = $output->original === null ? $full : $output->original->fullEnhancementLayer;

        $checked = $this->checkOutput($output->path, $stream);
        if ($checked instanceof Result) {
            return Result::commandFailure('Could not check the converted file')->withCause($checked);
        }
        if ($checked !== null) {
            return Result::commandFailure("The converted file is not what was expected\n" . $checked);
        }

        $reviewReason = $this->holdWhenUnsure($taskRunFile, $full ? self::FULL_LAYER_DROPPED : null, 'the converted file waits');
        $installed = $this->fileInstaller->installNewVersion($taskRunFile, $output->path)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the converted file')->withCause($installed);
        }
        $this->rewriter->cleanup($output->path);

        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->report(self::report($full, false, $reviewReason))
            ->build();

        return Result::successWithObject($reviewReason === null ? $outcome : $outcome->needingALook($reviewReason));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->rewriter->cleanup();
    }

    /**
     * What is wrong with the converted file as MediaInfo reads it, or null when it holds Dolby
     * Vision profile 8.1 on an HDR10 base layer with no enhancement layer, in one video track
     * with the original picture's frame count.
     * A read a time limit ended says nothing of the file, so its failure is the answer.
     *
     * @return string|Result<never>|null
     */
    private function checkOutput(string $path, DolbyVisionStream $original): string|Result|null
    {
        $read = $this->mediainfoService->getMediaInfoForPathInMemory($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return WorkStops::in($read) === null ? 'MediaInfo could not read it' : $read;
        }
        /** @var list<MediaInfoVideo> $videoTracks */
        $videoTracks = array_values($read->getValue()->videoTracks);
        $converted = DolbyVisionStream::fromVideoTracks($videoTracks);
        if ($converted === null) {
            return 'MediaInfo reads no Dolby Vision in it';
        }
        if ($converted->profileName() !== '8.1' || $converted->hasEnhancementLayer()) {
            return 'MediaInfo reads Dolby Vision profile ' . $converted->profileName() . ' with ' . $converted->layers;
        }
        $frames = $videoTracks[$converted->videoIndex]->frameCount;
        if ($original->frameCount !== null && $frames !== null && $frames !== $original->frameCount) {
            return 'MediaInfo reads ' . $frames . ' frames where the original has ' . $original->frameCount;
        }

        return null;
    }

    private static function report(bool $fullLayer, bool $dryRun, ?string $reviewReason): FileReport
    {
        $report = FileReport::summary(
            ($dryRun ? 'Would convert' : 'Converted') . ' Dolby Vision profile 7 '
            . ($fullLayer ? 'with a full enhancement layer' : 'with a minimal enhancement layer') . ' to profile 8.1',
        );

        return $reviewReason === null ? $report : $report->withDetail(FileReportDetail::text($reviewReason));
    }

    private function fullLayerOption(): string
    {
        $value = Cast::toString($this->taskRunOptions->get('full_enhancement_layer', self::FULL_LAYER_CONVERT), self::FULL_LAYER_CONVERT);

        return $value === self::FULL_LAYER_SKIP ? self::FULL_LAYER_SKIP : self::FULL_LAYER_CONVERT;
    }
}
