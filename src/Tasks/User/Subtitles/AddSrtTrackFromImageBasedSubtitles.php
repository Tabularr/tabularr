<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\AddedSrtTrackName;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tools\Provisioning\OcrModel;

/**
 * Reads each image-based subtitle track inside a video, a Blu-ray's PGS, a DVD's VobSub, or a
 * television recording's DVB, with Tesseract, as Add SRT Files from Image-Based Subtitles does
 * through {@see ImageBasedTrackReader}, and adds what it read as an SRT track right after the track
 * it was read from, which stays as it was, with its flags. {@see ConvertImageBasedSubtitlesToSrtTracks}
 * is this task with each SRT track in the place of its image-based track, through
 * {@see keepsTheImageBasedTracks()}, {@see writeTracks()}, and {@see report()}.
 *
 * Tesseract misreads some cues, so the new video always waits in Staged Files for a person,
 * whatever Finished Output says: the tracks are added to a new copy of the video, the original is
 * untouched until a person accepts the copy, and a rejected copy goes as Staged Files rejects any.
 * The copy takes the video's disk space a second time while it waits.
 *
 * The new track takes the source track's language and flags, a title from
 * {@see AddedSrtTrackName}, and no Default flag, so a player shows what it showed before. A track
 * whose SRT track an earlier run added, found by that title and the language, is left with a line
 * that says so.
 */
#[Task(
    key             : '2cb5ac23',
    label           : 'Add SRT Tracks from Image-Based Subtitles',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It reads each image-based track as text with the model of its language and keeps every track of the video, so its options hold every choice a person could change.',
    ]),
    description     : 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and added to it as SRT tracks, and the image-based tracks are kept as they are. The video waits in Staged Files for a person to check the new tracks.',
    changeVerb      : 'edited',
    icon            : 'fa-glasses',
    category        : 'subtitles',
    defaults        : [
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'languages'          => AddSrtFilesFromImageBasedSubtitles::DEFAULT_LANGUAGES,
        // Every video waits for a person whatever the run says, as Split Multi-Episode Files declares.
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
            'earlier_defaults' => AddSrtFilesFromImageBasedSubtitles::EARLIER_LANGUAGES,
        ],
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    notice          : [
        'message' => 'The video waits for you to accept it, and until then its copy takes the video\'s disk space a second time.',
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
    searchTerms: ['OCR', 'Tesseract', 'SUP', 'bitmap'],
    // Every file waits for the same reason, that Tesseract can misread a cue.
    reviewReasonForEveryFile: true,
)]
class AddSrtTrackFromImageBasedSubtitles extends AbstractBatchProcessor implements ChecksFileNeedsInterface
{
    use SkipsStaleMediaInfo;

    /** Why every video waits, which the Staged Files page shows on its row. */
    public const string WAITS = 'Tesseract can misread a cue of an image-based subtitle, so the video waits for you to check its new SRT tracks.';

    #[SkipReason(when: 'The video has no image-based subtitle track, a PGS, VobSub, or DVB track.')]
    private const string NO_IMAGE_BASED = 'The video has no image-based subtitle track';

    #[SkipReason(when: 'No image-based subtitle track of the video can be read, and the tracks give different reasons, such as one tagged undetermined and one whose language has no installed model. A line for each track says which. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string NONE_READABLE = '{count} image-based subtitle tracks cannot be read, for {reasons} different reasons';

    #[SkipReason(when: 'Every image-based subtitle track of the video is a VobSub track of a VOB or an MPG file, which keeps neither its language nor its colors, because a DVD keeps both in its IFO files, and no IFO file that belongs to the video is beside it. The line under the result names the IFO file of a VOB.', blocked: true)]
    private const string PROGRAM_STREAM = 'The {container} file holds neither the language nor the colors of its VobSub subtitles, so Tabularr cannot read them';

    #[SkipReason(when: 'Every image-based subtitle track of the video is tagged undetermined, so Tabularr does not know which model to read it with. *Set Languages of Undetermined Subtitle Tracks* reads the language.', blocked: true)]
    private const string UNDETERMINED = 'Every image-based subtitle track of the video is tagged undetermined';

    #[SkipReason(when: '*Track Languages to Convert* leaves out the language of every image-based subtitle track of the video.')]
    private const string LEFT_OUT = '*Track Languages to Convert* leaves out the language of every image-based subtitle track';

    #[SkipReason(when: 'Every image-based subtitle track of the video is in a language Tabularr has no Tesseract model of.', blocked: true)]
    private const string NO_MODEL = 'Tabularr has no model to read {language}';

    #[SkipReason(when: 'The model of the language of every image-based subtitle track is not installed. The result says which button on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' installs it.', blocked: true)]
    private const string MODEL_NOT_INSTALLED = "Tesseract's {language} model is not installed";

    #[SkipReason(when: 'Every image-based subtitle track of the video already has the SRT track an earlier run added beside it, found by its title and language. The result names each track.')]
    private const string ALREADY_ADDED = 'Every image-based subtitle track already has the SRT track an earlier run added';

    #[SkipReason(when: 'Tesseract read no text in any image-based subtitle track of the video, so no SRT track was added.', blocked: true)]
    private const string NO_TEXT = 'Tesseract read no text in the image-based subtitles';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly ImageBasedTrackReader $reader,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly PictureSubtitleExtractor $extractor,
        private readonly PictureSubtitleOcr $ocr,
        protected readonly EmbeddedTrackRewriter $trackRewriter,
        private readonly SubtitlesWorkflow $subtitlesWorkflow,
        private readonly FileTransfer $transfer,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly ImageBasedModelNeeds $modelNeeds,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** A run reads only the videos whose MediaInfo lists a PGS, VobSub, or DVB track. */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(
            $this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', SqlFragment::raw("mt.format IN ('PGS', 'VobSub', 'DVB Subtitle')")),
            new SqlPlaceholderAllocator(),
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $tracksResult = $this->reader->tracks($taskRunFile);
        $stale = $this->staleMediaInfoSkip($tracksResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        if ($stale !== null) {
            return $stale;
        }
        if ($tracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        $tracks = $tracksResult->getValue();
        $images = ImageBasedTrackReader::imageBased($tracks);
        if ($images->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_IMAGE_BASED));
        }

        $chosen = $this->taskRunOptions->getList('languages', AddSrtFilesFromImageBasedSubtitles::DEFAULT_LANGUAGES);
        /** @var list<array{track: SubtitleTrack, model: OcrModel, name: string}> $planned */
        $planned = [];
        $notes = [];
        foreach ($images as $track) {
            $model = $this->reader->modelFor($taskRunFile, $track, $chosen, 'Track Languages to Convert');
            if ($model instanceof ImageBasedTrackGap) {
                $notes[] = self::noteOf($model);
                continue;
            }
            $format = self::formatOf($track);
            $name = AddedSrtTrackName::of($track->getTitle(), $format);
            if ($this->keepsTheImageBasedTracks() && AddedSrtTrackName::alreadyIn($track, $format, $tracks)) {
                $line = ImageBasedTrackReader::trackName($track) . ' already has the SRT track ' . $name . ', which an earlier run added.';
                $notes[] = new SkipNote(TaskSkip::of(self::ALREADY_ADDED)->withDetail(FileReportDetail::text($line)), $line);
                continue;
            }
            $planned[] = ['track' => $track, 'model' => $model, 'name' => $name];
        }
        if ($planned === []) {
            return ItemResult::skipped(TaskSkip::fromNotes(self::NONE_READABLE, $notes), 'No image-based subtitle track was read.');
        }
        if ($this->runOptions->isDryRun()) {
            // A MOV the rewrite would skip for a language its table lacks is skipped here too.
            $refused = $this->trackRewriter->checkInADryRun($taskRunFile)->log($this->resultHandler, __METHOD__);

            return $refused->isFailure() ? $refused : Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($this->report($planned, [], $notes, true))->build());
        }

        $chosenTracks = new SubtitleTrackCollection(array_map(static fn(array $entry): SubtitleTrack => $entry['track'], $planned));
        $taskRunFile->setItemDataValue('tracks', $chosenTracks);
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $extracted = $this->extractor->extract($taskRunFile, $chosenTracks);
        if ($extracted->isFailure()) {
            return Result::dependencyFailure('Could not extract the image-based subtitles')->withCause($extracted);
        }

        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $additions = [];
        $read = [];
        foreach ($planned as $entry) {
            $track = $entry['track'];
            $this->logger->verbose('Reading ' . ImageBasedTrackReader::trackName($track) . ' with the ' . $entry['model']->language . ' model...', LogCategory::forClass(self::class));
            $text = $this->ocr->read($track->getSubtitleFile()->getRealPath(), $entry['model'], video: $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return Result::commandFailure("Could not read an image-based subtitle\n" . ImageBasedTrackReader::trackName($track))->withCause($text);
            }
            $cues = $text->getValue();
            if ($cues['cues'] === []) {
                $notes[] = new SkipNote(TaskSkip::of(self::NO_TEXT), ImageBasedTrackReader::trackName($track) . ' holds no text Tesseract could read, so no SRT track was added for it.');
                continue;
            }
            $srtPath = $track->getSubtitleFile()->getRealPath() . '.srt';
            $written = $this->transfer->writeFile($srtPath, PictureSubtitleOcr::srt($cues['cues']), TransferOptions::labeled('write-ocr-subtitle-track'))->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return Result::fileSystemFailure("Could not write the SRT text read from an image-based subtitle\n" . ImageBasedTrackReader::trackName($track))->withCause($written);
            }
            $this->subtitleHelper->addTempFile($srtPath);
            $additions[] = new SubtitleTrackAddition(
                $isMkv ? TrackRewrite::atStreamIndex($track->getId(), $track->getUid()) : TrackRewrite::atSubtitleOrdinal($track->getId()),
                $srtPath,
                $entry['name'],
            );
            $read[] = ['track' => $track, 'name' => $entry['name'], 'cues' => count($cues['cues']), 'unread' => $cues['unread']];
        }
        if ($additions === []) {
            return ItemResult::skipped(TaskSkip::fromNotes(self::NONE_READABLE, $notes), 'No image-based subtitle track was read.');
        }

        // Every output waits for a person, whatever Finished Output says, so the installer holds it.
        $taskRunFile->setHoldsOutput(true);
        $written = $this->writeTracks($taskRunFile, $additions);
        if ($written->isFailureOrNoOp()) {
            return Result::commandFailure('Could not write the SRT tracks into the video')->withCause($written);
        }
        $held = $this->subtitlesWorkflow->finalize($taskRunFile, $chosenTracks, $written->getValue())->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return Result::fileSystemFailure('Could not hold the new video for you to accept')->withCause($held);
        }
        // The rewriter recorded each new track on the video, with no text before it, because
        // Tesseract read it from pictures, and the run's report lists them.
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())->markChanged()->report($this->report($planned, $read, $notes, false))->build()->needingALook(self::WAITS),
        );
    }

    /**
     * Whether the image-based tracks stay in the video beside the SRT tracks, as they do here, so a
     * track whose SRT track an earlier run added is left. Convert Image-Based Subtitles to SRT
     * Tracks puts each SRT track in the place of its image-based track instead.
     */
    protected function keepsTheImageBasedTracks(): bool
    {
        return true;
    }

    /**
     * Writes the video's new copy with the SRT tracks, each right after the track it was read
     * from, and returns the copy's temp path.
     *
     * @param list<SubtitleTrackAddition> $additions
     * @return Result<string>
     */
    protected function writeTracks(TaskRunFile $taskRunFile, array $additions): Result
    {
        $added = $this->trackRewriter->addBeside($taskRunFile, $additions)->log($this->resultHandler, __METHOD__);

        if (!$added->isSuccess()) {
            return Result::commandFailure('Could not add the SRT tracks')->withCause($added);
        }

        return Result::successWithString($added->getValue()->path);
    }

    /** The sets of Tesseract models that are not wholly installed, each with the button that installs it. */
    #[\Override]
    public function missingNeeds(): array
    {
        return $this->modelNeeds->missing();
    }

    /** The files of `$paths` that wait for a model that is not installed, judged from the tracks MediaInfo stored. */
    #[\Override]
    public function filesWaitingFor(array $paths, array $missing): array
    {
        return $this->modelNeeds->filesWaitingFor($paths, $missing, $this->taskRunOptions->getList('languages', AddSrtFilesFromImageBasedSubtitles::DEFAULT_LANGUAGES));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var SubtitleTrackCollection|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
        if ($tracks !== null) {
            $this->extractor->release($tracks);
        }
    }

    /** The track's format as a person names it, which the new track's title names. */
    private static function formatOf(SubtitleTrack $track): string
    {
        return PictureSubtitleExtractor::isDvb($track) ? SubtitleFormat::Dvb->label() : SubtitleFormat::fromExtension($track->getExtension())->label();
    }

    /** The note of a track the reader cannot read, under the reason this task declares for its kind. */
    private static function noteOf(ImageBasedTrackGap $gap): SkipNote
    {
        $cause = match ($gap->kind) {
            ImageBasedTrackGapKind::ProgramStream => TaskSkip::of(self::PROGRAM_STREAM, container: $gap->container),
            ImageBasedTrackGapKind::Undetermined => TaskSkip::of(self::UNDETERMINED),
            ImageBasedTrackGapKind::LeftOut => TaskSkip::of(self::LEFT_OUT),
            ImageBasedTrackGapKind::NoModel => TaskSkip::of(self::NO_MODEL, language: $gap->language),
            ImageBasedTrackGapKind::ModelNotInstalled => TaskSkip::of(self::MODEL_NOT_INSTALLED, language: $gap->language),
        };

        return new SkipNote($cause, $gap->line, $gap->step);
    }

    /**
     * What the run added or would add: the tracks it read, a line for each track whose cues
     * Tesseract read no text in, and a line for each track it left as it is. The cue count of each
     * new track and the note of the cues it left out go with the track, in the order the report's
     * subtitle outputs list them, which the Outputs table of Staged Files shows.
     *
     * @param list<array{track: SubtitleTrack, model: OcrModel, name: string}> $planned
     * @param list<array{track: SubtitleTrack, name: string, cues: int, unread: int}> $read
     * @param list<SkipNote> $notes
     */
    protected function report(array $planned, array $read, array $notes, bool $dryRun): FileReport
    {
        $noun = static fn(int $count): string => CountFormatter::withNoun($count, 'SRT track', 'SRT tracks') . ' read from ' . ($count === 1 ? 'an image-based subtitle' : 'image-based subtitles');
        $report = FileReport::summary($dryRun ? 'Would add ' . $noun(count($planned)) : 'Added ' . $noun(count($read)));

        return $this->withCuesAndNotes($report, $read, $notes);
    }

    /**
     * The report with a line for each track whose cues Tesseract read no text in, the cue count of
     * each new track, and a line for each track the run left as it is.
     *
     * @param list<array{track: SubtitleTrack, name: string, cues: int, unread: int}> $read
     * @param list<SkipNote> $notes
     */
    protected function withCuesAndNotes(FileReport $report, array $read, array $notes): FileReport
    {
        $cues = [];
        foreach ($read as $position => $entry) {
            $cues[] = new OutputCues(OutputCues::track($position), $entry['cues'], $entry['unread'] > 0 ? OcrCuesLeftOut::note($entry['unread']) : '');
            if ($entry['unread'] > 0) {
                $number = ($entry['track']->getSourceKindOrder() ?? $entry['track']->getId()) + 1;
                $report = $report->withDetail(FileReportDetail::text(OcrCuesLeftOut::line($number, $this->reader->languageCode($entry['track']), $entry['unread'])));
            }
        }
        if ($cues !== []) {
            $report = $report->withOutputCues($cues);
        }
        foreach (SkipNote::details($notes) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }
}
