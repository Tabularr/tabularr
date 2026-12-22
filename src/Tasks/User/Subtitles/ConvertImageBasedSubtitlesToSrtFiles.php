<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\TrackReplacement;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;

/**
 * Add SRT Files from Image-Based Subtitles with the image-based tracks taken out of the video once
 * a person accepts the SRT files, so no original track is left behind.
 *
 * The run reads each image-based track and writes its SRT file as
 * {@see AddSrtFilesFromImageBasedSubtitles} does, and then writes a copy of the video without the
 * tracks it read, through {@see TrackRemovalWriter}. The SRT files and the copy wait together in
 * Staged Files on one row, whatever Finished Output says, where Edit Cues opens each SRT file as it
 * does for the Add task. Accept puts the SRT files beside the video and the copy in the video's
 * place, with the video in the trash, as every rewrite keeps it, and Reject leaves the video as it
 * was. The copy takes the video's disk space a second time while it waits.
 *
 * A track the run could not read as text, such as one tagged undetermined, stays in the video,
 * and a video other than an MKV, an MP4, an M4V, or a MOV file is left as it is, because Tabularr
 * removes tracks from those containers only.
 */
#[Task(
    key             : 'e3d29fdc',
    label           : 'Convert Image-Based Subtitles to SRT Files',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'edit',
    ]),
    description     : 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and written as SRT files beside it. When you accept them in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ', the image-based tracks are removed from the video.',
    changeVerb      : 'converted',
    icon            : 'fa-file-word',
    category        : 'subtitles',
    defaults        : [
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'languages'          => AddSrtFilesFromImageBasedSubtitles::DEFAULT_LANGUAGES,
        // Every SRT file and the video wait for a person whatever the run says.
        FinishedOutput::OPTION => 'always-wait',
    ],
    optionsSchema   : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => AddSrtFilesFromImageBasedSubtitles::LANGUAGES_DESCRIPTION,
            'heading'     => 'Tracks',
        ],
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    notice          : [
        'message' => 'The video waits for you to accept it with its SRT files, and until then its copy takes the video\'s disk space a second time.',
        'type' => 'info',
    ],
    requiredTools   : [ExternalTool::Tesseract],
    toolsFor        : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        AddSrtFilesFromImageBasedSubtitles::VOBSUB_OUTSIDE_MKV => [ExternalTool::Ffmpeg, ExternalTool::MkvExtract],
        AddSrtFilesFromImageBasedSubtitles::DVB_TRACK => [ExternalTool::Ffmpeg],
    ],
    models          : [TaskModel::TesseractEnglish],
    removesTracks   : true,
    replacesTracksWith: TrackReplacement::ImageBasedWithSrtFiles,
    searchTerms     : ['OCR', 'Tesseract', 'SUP', 'bitmap'],
    // Every file waits for the same reason, that Tesseract can misread a cue.
    reviewReasonForEveryFile: true,
)]
class ConvertImageBasedSubtitlesToSrtFiles extends AddSrtFilesFromImageBasedSubtitles
{
    #[SkipReason(when: 'The video is not an MKV, MP4, M4V, or MOV file, the containers Tabularr removes tracks from. *Convert to MKV* makes it an MKV file.', blocked: true)]
    private const string CONTAINER = 'Tabularr removes tracks only from MKV, MP4, M4V, and MOV files';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        MkvMergeProvider $mkvMergeProvider,
        SubtitleTrackProvider $subtitleTrackProvider,
        ContainerSubtitleTracks $containerTracks,
        SubtitleHelper $subtitleHelper,
        PictureSubtitleExtractor $extractor,
        PictureSubtitleOcr $ocr,
        OcrModelCatalog $modelCatalog,
        OcrModels $models,
        LanguageUtils $languageUtils,
        LanguageMatcher $languageMatcher,
        OutputTempPathProvider $tempPaths,
        FileTransfer $transfer,
        LiveFileQuery $liveFileQuery,
        TaskRunOptions $taskRunOptions,
        ImageBasedModelNeeds $modelNeeds,
        private readonly TrackRemovalWriter $removalWriter,
    ) {
        parent::__construct(
            $config,
            $logger,
            $resultHandler,
            $mkvMergeProvider,
            $subtitleTrackProvider,
            $containerTracks,
            $subtitleHelper,
            $extractor,
            $ocr,
            $modelCatalog,
            $models,
            $languageUtils,
            $languageMatcher,
            $tempPaths,
            $transfer,
            $liveFileQuery,
            $taskRunOptions,
            $modelNeeds,
        );
    }

    /** A video in a container Tabularr cannot remove tracks from is left before any track is read. */
    #[\Override]
    protected function leftAsItIs(TaskRunFile $taskRunFile): ?Result
    {
        return ContainerFormat::fromExtension($taskRunFile->getExtension()) === null ? ItemResult::skipped(TaskSkip::of(self::CONTAINER)) : null;
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        parent::processItemCleanup($taskRunFile);
        $this->removalWriter->cleanup();
    }

    /** Why every output waits, which the Staged Files page shows on its row, with when the tracks leave the video. */
    public const string WAITS_WITH_THE_VIDEO = 'Tesseract can misread a cue of an image-based subtitle, so the SRT file waits for you to check it in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ', and the video keeps its image-based tracks until you accept it.';

    #[\Override]
    protected function waits(): string
    {
        return self::WAITS_WITH_THE_VIDEO;
    }

    #[\Override]
    protected function changesTheVideo(): bool
    {
        return true;
    }

    /**
     * A MOV whose copy without the read tracks would lose a language is skipped with the reason, as
     * the real run skips it when it writes the copy.
     */
    #[\Override]
    protected function dryRunRefusal(TaskRunFile $taskRunFile, array $planned): ?Result
    {
        $orders = array_map(static fn(SubtitleTrack $track): ?int => $track->getStreamOrder(), $planned);
        $checked = $this->removalWriter->checkInADryRun($taskRunFile, 'subtitle', $orders, byIndex: strtolower($taskRunFile->getExtension()) !== 'mkv')
            ->log($this->resultHandler, __METHOD__);

        return $checked->isFailure() ? Result::commandFailure('Could not remove the image-based subtitle tracks', $checked->getLogLevel())->withCause($checked) : null;
    }

    /**
     * The video without the tracks an SRT file was read from, written as a held output and staged
     * as the video's replacement, so Accept installs it with the SRT files and Reject discards it.
     */
    #[\Override]
    protected function stagedVideo(TaskRunFile $taskRunFile, array $read): array|Result
    {
        if ($read === []) {
            return [];
        }
        $orders = array_map(static fn(SubtitleTrack $track): ?int => $track->getStreamOrder(), $read);
        // The writer's install holds the copy rather than installing it, which this run takes
        // back as a staged file beside the SRT files.
        $taskRunFile->setHoldsOutput(true);
        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $removed = $this->removalWriter->remove($taskRunFile, 'subtitle', $orders, byIndex: !$isMkv)->log($this->resultHandler, __METHOD__);
        if ($removed->isFailureOrNoOp()) {
            return Result::commandFailure('Could not remove the image-based subtitle tracks')->withCause($removed);
        }
        $held = $taskRunFile->takeHeldOutput();
        if ($held === null) {
            return Result::logicFailure(NameMark::fromStars('The video without its image-based subtitle tracks was not held for *Staged Files*'));
        }

        return [new StagedFile($held->tempPath, $held->finalPath, StagedFileRole::Replacement)];
    }
}
