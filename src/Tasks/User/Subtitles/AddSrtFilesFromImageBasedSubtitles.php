<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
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
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;

/**
 * Reads each image-based subtitle track inside a video, a Blu-ray's PGS, a DVD's VobSub, or a
 * television recording's DVB, with Tesseract and writes what it reads as an SRT file beside the video, which always waits in Staged
 * Files for a person to check, whatever Finished Output says. The image-based tracks stay in the
 * video. {@see ConvertImageBasedSubtitlesToSrtFiles} is this task with the tracks removed on Accept,
 * through the hooks {@see changesTheVideo()} and {@see stagedVideo()}.
 *
 * Tesseract reads a track with the model of the track's language, which Tabularr downloaded, and
 * the text takes Fix Subtitles' repairs of what OCR misreads in the track's language, where that
 * language has a list, and the repairs measured on real subtitles, as
 * {@see \App\MediaProcessing\Subtitles\Ocr\OcrRepairs} holds them. Measured on real
 * English Blu-ray subtitles of 87 titles, one to three cues in a hundred still need a correction,
 * and on drawn subtitles of the other languages four to seven, with 16 in Korean and 29 in Greek,
 * so a person reads the file in Edit Subtitles before it is accepted. No reader marks italics, so
 * the SRT has none.
 *
 * The output is a file beside the video rather than a track in it, `<video stem>.<language>.srt`
 * with `.sdh` and `.forced` as Extract Subtitles names them, because a file is what Edit Subtitles
 * corrects, the staged output is the size of a subtitle rather than of a video, and the picture
 * track stays where it is to compare against. A track whose language has no installed model, and a
 * track tagged undetermined, is left with a line that says why.
 *
 * {@see PictureSubtitleExtractor} writes each track as its reader takes it, a VobSub track of a
 * container other than MKV through a temp MKV and a DVB track of any container as a transport
 * stream, and text read from a DVB track takes the repairs measured on real DVB tracks too.
 */
#[Task(
    key             : '38fe7369',
    label           : 'Add SRT Files from Image-Based Subtitles',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::OpenEditor, [
        'label' => 'Open in Edit Subtitles', 'editor' => 'edit-subtitles', 'step' => 'edit',
    ]),
    description     : 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and written as SRT files beside it, and the image-based tracks are kept as they are. The SRT files wait in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' for a person to check.',
    changeVerb      : 'converted',
    icon            : 'fa-closed-captioning',
    category        : 'subtitles',
    defaults        : [
        'include_extensions' => self::DEFAULT_INCLUDE_EXTS,
        'languages'          => self::DEFAULT_LANGUAGES,
        // Every SRT file waits for a person whatever the run says, and Settings → Tasks says so.
        FinishedOutput::OPTION => 'always-wait',
    ],
    optionsSchema   : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => self::LANGUAGES_DESCRIPTION,
            'heading'     => 'Tracks',
            'earlier_defaults' => self::EARLIER_LANGUAGES,
        ],
    ],
    mutatesFiles    : false,
    requiredTools   : [ExternalTool::Tesseract],
    toolsFor        : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        self::VOBSUB_OUTSIDE_MKV => [ExternalTool::Ffmpeg, ExternalTool::MkvExtract],
        self::DVB_TRACK => [ExternalTool::Ffmpeg],
    ],
    models          : [TaskModel::TesseractEnglish],
    searchTerms: ['OCR', 'Tesseract', 'SUP', 'bitmap'],
    // Every file waits for the same reason, that Tesseract can misread a cue.
    reviewReasonForEveryFile: true,
)]
class AddSrtFilesFromImageBasedSubtitles extends AbstractBatchProcessor implements ChecksFileNeedsInterface
{
    use SkipsStaleMediaInfo;

    /**
     * @var list<string> The containers a Blu-ray's PGS tracks, a DVD's VobSub tracks, and a
     *     television recording's DVB tracks are found in.
     */
    public const array DEFAULT_INCLUDE_EXTS = ['mkv', 'm2ts', 'mts', 'ts', 'mp4', 'm4v', 'mov', 'vob', 'mpg', 'mpeg'];

    /**
     * The MPEG program streams, a DVD's VOB files and their kin, which hold neither a track's
     * language nor a VobSub track's colors, because a DVD keeps both in its IFO files. A track whose
     * IFO file is beside its VOB carries both as its DVD stream and is read.
     *
     * @var list<string>
     */
    private const array PROGRAM_STREAMS = ['vob', 'mpg', 'mpeg'];

    /** The files whose VobSub tracks need FFmpeg and mkvextract, which completes "... needs FFmpeg". */
    public const string VOBSUB_OUTSIDE_MKV = 'A VobSub track of a file other than an MKV';

    /** The tracks FFmpeg copies for the DVB reader, which completes "... needs FFmpeg". */
    public const string DVB_TRACK = 'A DVB track';

    /**
     * English, so a run reads one language rather than every language with a model, which costs
     * the time of a Tesseract read for each track nobody asked for. A person who wants another
     * language sets it, and one who clears the field gets every language.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGES = ['en', 'enm'];

    /**
     * The blank default the image-based tasks had before English, which a saved set of options
     * that left the field out keeps, so a preset, a schedule, or a trigger made before the change
     * reads every language as it did.
     *
     * @var list<array{version: int, value: list<string>, saved: string}>
     */
    public const array EARLIER_LANGUAGES = [['version' => 4, 'value' => [], 'saved' => TaskOptionHistory::KEEP]];

    /** What Track Languages to Convert does in each image-based task, which names the default and what a blank field reads. */
    public const string LANGUAGES_DESCRIPTION = 'Only image-based subtitle tracks in these languages are read, English by default. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own. Clear the field to read every language Tabularr has a model for.';

    /**
     * Why every output waits, which the Staged Files page shows on its row. It names no share of
     * cues, because the share was measured on real subtitles of English alone and is larger in
     * the other languages.
     */
    public const string WAITS = 'Tesseract can misread a cue of an image-based subtitle, so the SRT file waits for you to check it in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . '.';

    #[SkipReason(when: 'The video has no image-based subtitle track.')]
    private const string NO_PICTURES = 'The video has no image-based subtitle track';

    #[SkipReason(when: 'No image-based subtitle track of the video can be converted, and the tracks give different reasons, such as one tagged undetermined and one whose language has no installed model. A line for each track says which. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string NONE_READABLE = '{count} image-based subtitle tracks cannot be converted, for {reasons} different reasons';

    #[SkipReason(when: 'Every image-based subtitle track of the video is a VobSub track of a VOB or an MPG file, which keeps neither, because a DVD keeps both in its IFO files, and no IFO file that belongs to the video is beside it. The line under the result names the IFO file of a VOB.', blocked: true)]
    private const string PROGRAM_STREAM = 'The {container} file holds neither the language nor the colors of its VobSub subtitles, so Tabularr cannot read them';

    #[SkipReason(when: 'Every image-based subtitle track of the video is tagged undetermined, so Tabularr does not know which model to read it with. *Set Languages of Undetermined Subtitle Tracks* reads the language.', blocked: true)]
    private const string UNDETERMINED = 'Every image-based subtitle track of the video is tagged undetermined';

    #[SkipReason(when: '*Track Languages to Convert* leaves out the language of every image-based subtitle track of the video.')]
    private const string LEFT_OUT = '*Track Languages to Convert* leaves out the language of every image-based subtitle track';

    #[SkipReason(when: 'Every image-based subtitle track of the video is in a language Tabularr has no Tesseract model of.', blocked: true)]
    private const string NO_MODEL = 'Tabularr has no model to read {language}';

    #[SkipReason(when: 'The model of the language of every image-based subtitle track is not installed. The result says which button on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' installs it.', blocked: true)]
    private const string MODEL_NOT_INSTALLED = "Tesseract's {language} model is not installed";

    #[SkipReason(when: 'A subtitle file of the name each SRT file would take, such as `Movie.en.srt`, is already beside the video. The result names the file.', blocked: true)]
    private const string NAME_TAKEN = 'A subtitle file of the name the SRT file would take is already beside the video';

    #[SkipReason(when: 'Tesseract read no text in any image-based subtitle track of the video, so no SRT file was written.', blocked: true)]
    private const string NO_TEXT = 'Tesseract read no text in the image-based subtitles';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly SubtitleTrackProvider $subtitleTrackProvider,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly PictureSubtitleExtractor $extractor,
        private readonly PictureSubtitleOcr $ocr,
        private readonly OcrModelCatalog $modelCatalog,
        private readonly OcrModels $models,
        private readonly LanguageUtils $languageUtils,
        private readonly LanguageMatcher $languageMatcher,
        private readonly OutputTempPathProvider $tempPaths,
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

    /** MediaInfo names a VobSub track RLE, the way its pictures are packed, in a DVD's VOB file. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(
            $this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', SqlFragment::raw("mt.format IN ('PGS', 'VobSub', 'RLE', 'DVB Subtitle')")),
            new SqlPlaceholderAllocator(),
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $left = $this->leftAsItIs($taskRunFile);
        if ($left !== null) {
            return $left;
        }
        $tracksResult = $this->tracks($taskRunFile);
        $stale = $this->staleMediaInfoSkip($tracksResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        if ($stale !== null) {
            return $stale;
        }
        if ($tracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        /** @var SubtitleTrackCollection $tracks */
        $tracks = $tracksResult->getValue();
        $pictures = $tracks->filter(static fn(SubtitleTrack $track): bool => in_array(SubtitleFormat::fromExtension($track->getExtension()), [SubtitleFormat::Pgs, SubtitleFormat::VobSub], true)
            || PictureSubtitleExtractor::isDvb($track));
        if ($pictures->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_PICTURES));
        }

        [$planned, $notes] = $this->plan($taskRunFile, $pictures);
        if ($planned === []) {
            return ItemResult::skipped(TaskSkip::fromNotes(self::NONE_READABLE, $notes), 'No image-based subtitle track was converted.');
        }
        if ($this->runOptions->isDryRun()) {
            $refused = $this->dryRunRefusal($taskRunFile, array_column($planned, 'track'));
            if ($refused !== null) {
                return $refused;
            }

            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($this->report($planned, [], $notes, true))->build());
        }

        $chosen = new SubtitleTrackCollection(array_map(static fn(array $entry): SubtitleTrack => $entry['track'], $planned));
        $taskRunFile->setItemDataValue('tracks', $chosen);
        if ($this->changesTheVideo()) {
            $claim = $this->claimFileForMutation($taskRunFile);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
        }
        // The failure is returned with this as its cause and logged once, where the run logs what
        // the task returns, so the Events page shows it once.
        $extracted = $this->extractor->extract($taskRunFile, $chosen);
        if ($extracted->isFailure()) {
            return Result::dependencyFailure('Could not extract the image-based subtitles')->withCause($extracted);
        }

        $files = [];
        $read = [];
        foreach ($planned as $entry) {
            $track = $entry['track'];
            $this->logger->verbose('Reading ' . self::trackName($track) . ' with the ' . $entry['model']->language . ' model...', LogCategory::forClass(self::class));
            $text = $this->ocr->read($track->getSubtitleFile()->getRealPath(), $entry['model'], video: $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return Result::commandFailure("Could not read an image-based subtitle\n" . self::trackName($track))->withCause($text);
            }
            $cues = $text->getValue();
            if ($cues['cues'] === []) {
                $notes[] = new SkipNote(TaskSkip::of(self::NO_TEXT), self::trackName($track) . ' holds no text Tesseract could read, so no file was written for it.');
                continue;
            }
            $staged = $this->stage($taskRunFile, $entry['destination'], PictureSubtitleOcr::srt($cues['cues']));
            if ($staged instanceof Result) {
                return $staged;
            }
            $files[] = $staged;
            $read[] = ['track' => $track, 'name' => basename($entry['destination']), 'cues' => count($cues['cues']), 'unread' => $cues['unread']];
        }
        if ($files === [] && $notes !== []) {
            return ItemResult::skipped(TaskSkip::fromNotes(self::NONE_READABLE, $notes), 'No image-based subtitle track was converted.');
        }
        $video = $this->stagedVideo($taskRunFile, array_column($read, 'track'));
        if ($video instanceof Result) {
            $this->releaseStaged($files);

            return $video;
        }

        return Result::successWithObject(
            ProcessOutcome::staged(...$files, ...$video)->needingALook($this->waits())
                ->withReport($this->report($planned, $read, $notes, false)),
        );
    }

    /**
     * The refusal a dry run gives where the real run would refuse to write the video again, or null.
     * This task leaves the video as it is, so it has none.
     *
     * @param list<SubtitleTrack> $planned the tracks the run would read
     * @return Result<never>|null
     */
    protected function dryRunRefusal(TaskRunFile $taskRunFile, array $planned): ?Result
    {
        return null;
    }

    /**
     * The result of a video the task leaves before it reads a track, or null when it reads the
     * tracks. This task reads every video it is given.
     *
     * @return Result<mixed>|null
     */
    protected function leftAsItIs(TaskRunFile $taskRunFile): ?Result
    {
        return null;
    }

    /** Why every output waits, which the Staged Files page shows on its row. */
    protected function waits(): string
    {
        return self::WAITS;
    }

    /**
     * Whether the run changes the video, which it then claims before it reads the tracks, so no
     * other run changes the video at the same time. This task leaves the video as it is.
     */
    protected function changesTheVideo(): bool
    {
        return false;
    }

    /**
     * The staged files the run holds beside the SRT files it wrote, none here, because this task
     * keeps the image-based tracks. Convert Image-Based Subtitles to SRT Files holds the video
     * without the tracks the files were read from.
     *
     * @param list<SubtitleTrack> $read The tracks an SRT file was written from.
     * @return list<StagedFile>|Result<never>
     */
    protected function stagedVideo(TaskRunFile $taskRunFile, array $read): array|Result
    {
        return [];
    }

    /**
     * Deletes the SRT files the run wrote and gives their temp paths back, because the run holds
     * none of them when the video it holds beside them could not be made.
     *
     * @param list<StagedFile> $files
     */
    private function releaseStaged(array $files): void
    {
        foreach ($files as $file) {
            if (is_file(WindowsLongPath::forPhp($file->tempPath)) && !@unlink(WindowsLongPath::forPhp($file->tempPath))) {
                $this->logger->warning('Could not remove an SRT file the run wrote: ' . LogText::path($file->tempPath), LogCategory::forClass(static::class));
            }
            $this->tempPaths->release($file->tempPath);
        }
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
        return $this->modelNeeds->filesWaitingFor($paths, $missing, $this->taskRunOptions->getList('languages', self::DEFAULT_LANGUAGES));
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

    /**
     * The tracks to read, each with its model and the file it becomes, and a note for each track
     * left as it is, with its cause and the step a person takes.
     *
     * @return array{0: list<array{track: SubtitleTrack, model: OcrModel, destination: string}>, 1: list<SkipNote>}
     */
    private function plan(TaskRunFile $taskRunFile, SubtitleTrackCollection $pictures): array
    {
        $chosen = $this->taskRunOptions->getList('languages', self::DEFAULT_LANGUAGES);
        $video = $taskRunFile->getRealPath();
        $stem = dirname($video) . DIRECTORY_SEPARATOR . pathinfo($video, PATHINFO_FILENAME);
        $planned = [];
        $notes = [];
        $taken = [];
        $extension = strtolower(FileExtension::of($video));
        foreach ($pictures as $track) {
            $name = self::trackName($track);
            if ($track->getDvdStream() === null && in_array($extension, self::PROGRAM_STREAMS, true) && SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub) {
                $notes[] = new SkipNote(
                    TaskSkip::of(self::PROGRAM_STREAM, container: strtoupper($extension)),
                    $name . ' is a VobSub track of ' . (str_starts_with($extension, 'm') ? 'an ' : 'a ') . strtoupper($extension) . ' file, which holds neither the language of the track nor its colors, so Tabularr cannot read it.',
                    $track->getDvdGap(),
                );
                continue;
            }
            if (LanguageTagChecker::isUntagged($track->getLanguageTag())) {
                // Set Languages reads only the containers Edit Tracks edits, and Convert to MKV
                // makes any other video one of them, keeping its PGS and DVB tracks.
                $notes[] = new SkipNote(
                    TaskSkip::of(self::UNDETERMINED),
                    $name . ' is tagged undetermined, so Tabularr does not know which language to read it in.',
                    '*Set Languages of Undetermined Subtitle Tracks* reads the language of a track tagged undetermined'
                    . (in_array($extension, VideoContainers::EDIT_TRACKS, true) ? '.' : ' once *Convert to MKV* has made the video an MKV file.'),
                );
                continue;
            }
            $code = strtolower($this->languageUtils->normalizeToIso2($track->getLanguageTag()) ?? '');
            $language = $code === '' ? $track->getLanguageTag() : $this->languageUtils->displayName($code);
            if ($chosen !== [] && !$this->languageMatcher->matches($code, $chosen)) {
                $notes[] = new SkipNote(TaskSkip::of(self::LEFT_OUT), $name . ' is in ' . $language . ', which ' . NameMark::of('Track Languages to Convert') . ' leaves out.');
                continue;
            }
            $model = $this->modelCatalog->forLanguage($code);
            if ($model === null) {
                $notes[] = new SkipNote(TaskSkip::of(self::NO_MODEL, language: $language), $name . ' is in ' . $language . ', which Tabularr has no model to read.');
                continue;
            }
            if (!$this->models->isInstalled($model)) {
                $notes[] = new SkipNote(
                    TaskSkip::of(self::MODEL_NOT_INSTALLED, language: $model->language),
                    $name . ' is in ' . $model->language . ', whose model is not installed.',
                    ($this->modelCatalog->setOf($model->code) ?? OcrModelSet::English)->installStep(),
                );
                continue;
            }
            $suffix = '.' . $code . ($track->isHearingImpaired() ? '.sdh' : '') . ($track->isForced() ? '.forced' : '');
            $destination = $stem . $suffix . '.srt';
            if (isset($taken[$destination])) {
                $destination = $stem . $suffix . '.' . $track->getId() . '.srt';
            }
            if (file_exists(WindowsLongPath::forPhp($destination))) {
                $notes[] = new SkipNote(
                    TaskSkip::of(self::NAME_TAKEN)->withDetail(FileReportDetail::text($name . ' would be written as ' . basename($destination) . '.')),
                    'A subtitle file named ' . basename($destination) . ' is already beside the video, so ' . $name . ' was not converted.',
                );
                continue;
            }
            $taken[$destination] = true;
            $planned[] = ['track' => $track, 'model' => $model, 'destination' => $destination];
        }

        return [$planned, $notes];
    }

    /**
     * The SRT text written to a temp file and held in Staged Files beside the video. The free space
     * it needs is that of the text itself rather than that of the video.
     *
     * @return StagedFile|Result<never>
     */
    private function stage(TaskRunFile $taskRunFile, string $destination, string $srt): StagedFile|Result
    {
        $path = $this->tempPaths->forSource($taskRunFile->getRealPath(), 'srt', outputBytes: strlen($srt))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not write the SRT file')->withCause($path);
        }
        $temp = $path->getValue();
        $written = $this->transfer->writeFile($temp, $srt, TransferOptions::labeled('write-ocr-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->tempPaths->release($temp);

            return Result::fileSystemFailure('Could not write the SRT file')->withCause($written);
        }
        $there = FileStamp::of($destination);

        return new StagedFile($temp, $destination, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $there?->size, sourceMtime: $there?->mtime, sourceIdentity: $there?->identity, sourceEdges: StagedFile::edgesOf($there));
    }

    /**
     * The video's subtitle tracks: an MKV's as mkvmerge reads them, and any other video's as
     * {@see ContainerSubtitleTracks} reads them, numbered as FFmpeg extracts them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function tracks(TaskRunFile $taskRunFile): Result
    {
        if (!$this->isMatroska($taskRunFile)) {
            return $this->containerTracks->read($taskRunFile, withDvb: true)->log($this->resultHandler, __METHOD__);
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

    private function isMatroska(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }

    /**
     * What the run wrote or would write: the tracks it read, a line for each track whose cues
     * Tesseract read no text in, and a line for each track it left as it is. The cue count of
     * each SRT file and the note of the cues it left out go with the file, which the Outputs table
     * of Staged Files shows, so the row names no file and counts no cue that is not missing.
     *
     * @param list<array{track: SubtitleTrack, model: OcrModel, destination: string}> $planned
     * @param list<array{track: SubtitleTrack, name: string, cues: int, unread: int}> $read
     * @param list<SkipNote> $notes
     */
    private function report(array $planned, array $read, array $notes, bool $dryRun): FileReport
    {
        if ($dryRun) {
            $report = FileReport::summary('Would read ' . CountFormatter::withNoun(count($planned), 'image-based subtitle track', 'image-based subtitle tracks') . ' as text');
        } else {
            $report = FileReport::summary('Read ' . CountFormatter::withNoun(count($read), 'image-based subtitle track', 'image-based subtitle tracks') . ' as text');
            $cues = [];
            foreach ($read as $file) {
                $cues[] = new OutputCues($file['name'], $file['cues'], $file['unread'] > 0 ? OcrCuesLeftOut::note($file['unread']) : '');
                if ($file['unread'] > 0) {
                    $code = strtolower($this->languageUtils->normalizeToIso2($file['track']->getLanguageTag()) ?? '');
                    $report = $report->withDetail(FileReportDetail::text(OcrCuesLeftOut::line(self::trackNumber($file['track']), $code, $file['unread'])));
                }
            }
            $report = $report->withOutputCues($cues);
        }
        foreach (SkipNote::details($notes) as $line) {
            $report = $report->withDetail($line);
        }

        return $report;
    }

    /** The track's number as the report's lines name it, 2 for the video's second subtitle track. */
    private static function trackNumber(SubtitleTrack $track): int
    {
        return ($track->getSourceKindOrder() ?? $track->getId()) + 1;
    }

    private static function trackName(SubtitleTrack $track): string
    {
        return 'Subtitle ' . self::trackNumber($track);
    }
}
