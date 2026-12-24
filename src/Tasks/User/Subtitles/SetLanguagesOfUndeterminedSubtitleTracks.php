<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Batch\Models\MissingNeed;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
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
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;

/**
 * Sets the language of each text subtitle track inside a video that is tagged undetermined, from
 * the language its text reads as.
 *
 * The text is read by {@see LanguageTagChecker}, the reader Check Actual Subtitle Language uses,
 * and only a reliable reading sets a language. A PGS, VobSub, or DVB image-based subtitle is read the
 * same way once Tesseract and its language models are installed: {@see PictureSubtitleOcr} reads
 * {@see self::PICTURE_SAMPLE_CUES} cues spread over the track with every installed model at once,
 * and the text goes to the same reader by the same rule, a number measured on 2026-12-17 on
 * synthetic subtitles of every language Tabularr has a model of. A track Tabularr is not sure of,
 * and a picture track while Tesseract or every model is missing, keep their tag and are listed in
 * the file's result, so a person sets them in Edit Tracks. {@see PictureSubtitleExtractor} writes
 * each picture track as its reader takes it, from any container.
 *
 * An MKV's tracks are read with mkvmerge, and an MP4's or an M4V's through
 * {@see ContainerSubtitleTracks}, which numbers them as FFmpeg extracts them. A track is text when
 * mkvmerge says so or its format is a text one, because mkvmerge says nothing of a WebVTT track.
 *
 * A Matroska file is edited where it stands by mkvpropedit, and its track properties are stored
 * first so File History can put them back. Every other container is copied by FFmpeg with its
 * streams as they are and installs at once, as Remove Words from Track Titles installs it. The
 * run stages nothing, because a language Tabularr is not sure of is never written, so an output
 * holds nothing a person would need to look at first.
 */
#[Task(
    key                 : 'de89cee9',
    label               : 'Set Languages of Undetermined Subtitle Tracks',
    writesFiles         : true,
    schedulable         : Schedulable::Yes,
    triggerable         : Triggerable::Yes,
    keepsNoCopy         : true,
    fileHistoryRestores : true,
    description         : 'A subtitle track tagged undetermined, text or image-based, is tagged with the language its text reads as.',
    icon                : 'fa-earth-americas',
    category            : 'subtitles',
    defaults            : [
        'include_extensions' => self::DEFAULT_INCLUDE_EXTS,
        'languages'          => self::DEFAULT_LANGUAGES,
    ],
    optionsSchema       : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Languages to Set',
            'description' => 'A track is tagged only when its text reads as one of these languages. Leave it blank to set whichever language the text reads as.',
        ],
    ],
    mutatesFiles        : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes the languages the subtitles read as into their tracks. A wrong one is corrected in ' . NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' once the output is accepted.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor            : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        self::PICTURE_TRACK => [ExternalTool::Tesseract],
    ],
    models              : [TaskModel::TesseractEnglish],
    // Required Extensions was mkv, mp4, and m4v before version 3, when the task took MOV. A preset or
    // schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    searchTerms: ['detect language'],
)]
class SetLanguagesOfUndeterminedSubtitleTracks extends AbstractBatchProcessor implements ChecksFileNeedsInterface
{
    use SkipsStaleMediaInfo;

    /** @var list<string> The containers whose track languages Edit Tracks sets, the same tools writing them. */
    public const array DEFAULT_INCLUDE_EXTS = VideoContainers::EDIT_TRACKS;

    /** @var list<string> Blank, so the run writes whichever language the text reads as. */
    public const array DEFAULT_LANGUAGES = [];

    private const string CATEGORY = self::class;

    /** The tracks Tesseract reads the language of, which completes "... needs Tesseract". */
    public const string PICTURE_TRACK = 'An undetermined PGS, VobSub, or DVB track';

    /** Where a person installs Tesseract, which comes from the system rather than from Tabularr. */
    private const string INSTALL_TESSERACT = 'The Tesseract line on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' says how to install it.';

    /** The key of the English model an image-based subtitle waits for, see {@see missingNeeds()}. */
    private const string MODEL_NEED = 'tesseract-english';

    /**
     * How many cues of an image-based subtitle track Tesseract reads for its language. On synthetic
     * subtitles of every language Tabularr has a model of, read with every model at once, 60 cues
     * set the right language on each of 30 samples and 40 cues left one sample in eight unsure,
     * mostly Russian and Greek, whose letters Tesseract reads as Latin ones beside the other
     * models. No sample of any size was set to a wrong language. 60 cues take 3 to 11 seconds on
     * 8 cores.
     */
    public const int PICTURE_SAMPLE_CUES = 60;

    /**
     * A track whose cues read as another language in more than one of this many, of the cues that
     * name a language, stays undetermined, because a track that holds two languages, such as one
     * whose cues alternate English and Spanish or a dual subtitle, is not wholly either.
     */
    private const int MIXED_CUES_DENOMINATOR = 3;

    #[SkipReason(when: 'The file is a MOV, and the language Tabularr read for a subtitle track is one that QuickTime\'s own table of languages does not hold.', blocked: true)]
    private const string MOV_CANNOT_HOLD = 'A MOV file cannot hold {what}. Convert this video to MKV first';

    #[SkipReason(when: 'Every subtitle track of the video carries a language, or the video has no subtitle track.')]
    private const string NO_UNDETERMINED = 'No subtitle track is undetermined';

    #[SkipReason(when: 'The undetermined subtitle tracks are left for different reasons, such as one Tabularr is not sure of and an image-based subtitle that waits for Tesseract. A line for each track says which. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_FOR_REASONS = '{count} undetermined subtitle tracks were left, for {reasons} different reasons';

    #[SkipReason(when: 'Each undetermined subtitle track is an image-based subtitle, which Tabularr reads with Tesseract, and Tesseract is not installed. Its line on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' says how to install it, and *Edit Tracks* sets a language by hand.', blocked: true)]
    private const string TESSERACT_NOT_INSTALLED = 'Tesseract is not installed';

    #[SkipReason(when: 'Each undetermined subtitle track is an image-based subtitle, which Tabularr reads with Tesseract, and Tesseract cannot run, such as when no program is at the path set for it. The result says why.', blocked: true)]
    private const string TESSERACT_CANNOT_RUN = 'Tesseract cannot run';

    #[SkipReason(when: 'Each undetermined subtitle track is an image-based subtitle, which Tesseract reads with a language model, and no model is installed. *Install* beside *Tesseract* on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' installs the English one.', blocked: true)]
    private const string MODEL_NOT_INSTALLED = "Tesseract's English model is not installed";

    #[SkipReason(when: 'Each undetermined subtitle track is an image-based subtitle of a format that holds no text Tesseract can read. *Edit Tracks* sets its language by hand.', blocked: true)]
    private const string NO_TEXT = 'The undetermined image-based subtitles hold no text to read';

    #[SkipReason(when: 'Tabularr is not sure of the language of any undetermined text track, because each is too short, holds two languages, reads alike in two close languages, or holds too few words of a language it knows. The lines below the result name each track and why, and Edit Tracks sets the language by hand.', blocked: true)]
    private const string NONE_SURE = 'Tabularr is not sure of the language of any undetermined subtitle track';

    #[SkipReason(when: 'Each undetermined text track reads as a language that *Languages to Set* leaves out.')]
    private const string NONE_CHOSEN = 'No undetermined subtitle track reads as a language in *Languages to Set*';

    public function __construct(
        Config                                          $config,
        LoggerInterface                                 $logger,
        ResultHandler                                   $resultHandler,
        private readonly MkvMergeProvider               $mkvMergeProvider,
        private readonly SubtitleTrackProvider          $subtitleTrackProvider,
        private readonly ContainerSubtitleTracks        $containerTracks,
        private readonly SubtitleHelper                 $subtitleHelper,
        private readonly PictureSubtitleExtractor       $extractor,
        private readonly CueListLoader                  $cueListLoader,
        private readonly LanguageTagChecker             $languageTagChecker,
        private readonly LanguageUtils                  $languageUtils,
        private readonly LanguageMatcher                $languageMatcher,
        private readonly MkvPropEditProcessor           $mkvPropEditProcessor,
        private readonly FfmpegProcessor                $ffmpegProcessor,
        private readonly TrackPropertyRecorder          $trackPropertyRecorder,
        private readonly LiveFileQuery                  $liveFileQuery,
        private readonly TaskRunOptions                 $taskRunOptions,
        private readonly ToolAvailability               $toolAvailability,
        private readonly OcrModels                      $ocrModels,
        private readonly OcrModelCatalog                $ocrModelCatalog,
        private readonly PictureSubtitleOcr             $pictureOcr,
        private readonly StoredSubtitleTracks           $storedTracks,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * A run reads only the files whose MediaInfo lists a text track with no language, because
     * reading every video of a library with mkvmerge to find the few such tracks costs minutes.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $undetermined = $this->liveFileQuery->hasTrack(
            'mediainfo_text_tracks',
            'mt',
            SqlFragment::raw("mt.language IS NULL OR TRIM(mt.language) = '' OR LOWER(mt.language) = 'und'"),
        );

        return $this->liveFileQuery->select($undetermined, $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $tracksResult = $this->tracks($taskRunFile);
        $stale = $this->staleMediaInfoSkip($tracksResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::CATEGORY));
        if ($stale !== null) {
            return $stale;
        }
        if ($tracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        /** @var SubtitleTrackCollection $tracks */
        $tracks = $tracksResult->getValue();
        $undetermined = $tracks->filter(static fn(SubtitleTrack $track): bool => LanguageTagChecker::isUntagged($track->getLanguageTag()));
        if ($undetermined->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_UNDETERMINED));
        }

        $pictures = $undetermined->filter(static fn(SubtitleTrack $track): bool => !self::isText($track));
        $texts = $undetermined->filter(static fn(SubtitleTrack $track): bool => self::isText($track));
        $models = $this->readingModels();
        $readable = $models === [] ? new SubtitleTrackCollection([]) : $pictures->filter(self::isReadable(...));
        $notes = [];
        foreach ($pictures as $picture) {
            if (in_array($picture, $readable->toArray(), true)) {
                continue;
            }
            $format = self::pictureFormat($picture);
            $notes[] = self::isReadable($picture)
                ? $this->waitsForTesseract(self::trackName($picture) . ' is an image-based subtitle (' . $format . '), whose language Tabularr reads once Tesseract and its English model are installed, so it stays undetermined.')
                : new SkipNote(TaskSkip::of(self::NO_TEXT), self::trackName($picture) . ' is an image-based subtitle (' . $format . '), which has no text to read, so it stays undetermined.');
        }

        $toRead = new SubtitleTrackCollection([...$texts, ...$readable]);
        $read = $toRead->isEmpty() ? Result::successWithArray([]) : $this->readLanguages($taskRunFile, $texts, $readable, $models);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the language of the subtitle tracks')->withCause($read);
        }
        /** @var array{set: array<int, array{track: SubtitleTrack, code: string}>, unsure: list<string>, leftOut: list<string>} $languages */
        $languages = $read->getValue() + ['set' => [], 'unsure' => [], 'leftOut' => []];
        foreach ($languages['unsure'] as $line) {
            $notes[] = new SkipNote(TaskSkip::of(self::NONE_SURE)->withDetail(FileReportDetail::text($line)), $line);
        }
        foreach ($languages['leftOut'] as $line) {
            $notes[] = new SkipNote(TaskSkip::of(self::NONE_CHOSEN)->withDetail(FileReportDetail::text($line)), $line);
        }
        $toSet = $languages['set'];

        if ($toSet === [] && $notes !== []) {
            return $this->nothingSet($languages['leftOut'] !== [] && $languages['unsure'] === [] && count($notes) === count($languages['leftOut']), $notes);
        }

        $unheld = MovTrackLimits::unheld($taskRunFile->getExtension(), array_values(array_map(static fn(array $entry): array => ['kind' => 'text', 'language' => $entry['code']], $toSet)));
        if ($unheld !== null) {
            return ItemResult::skipped(TaskSkip::of(self::MOV_CANNOT_HOLD, what: $unheld));
        }
        $report = $this->report($toSet, $notes, $this->runOptions->isDryRun());
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(),
                'Dry run: subtitle track languages would be set.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $applied = $this->isMatroska($taskRunFile)
            ? $this->applyWithMkvPropEdit($taskRunFile, $toSet)
            : $this->applyWithFfmpeg($taskRunFile, $toSet);
        // Each writer words its own cause, so the failure goes up as it is.
        if ($applied->isFailure()) {
            return $applied;
        }
        if ($applied->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applied);
        }

        // The file changed where it stands, so its title gets a library scan in each media server,
        // which reads the tracks again.
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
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

    /** Whether Tesseract reads an image-based subtitle once it is installed: a PGS, VobSub, or DVB track of any container. */
    private static function isReadable(SubtitleTrack $track): bool
    {
        return PictureSubtitleExtractor::isDvb($track)
            || in_array(SubtitleFormat::fromExtension($track->getExtension()), [SubtitleFormat::Pgs, SubtitleFormat::VobSub], true);
    }

    /** Whether a track holds text: mkvmerge says so, or its format is SRT, ASS, SSA, WebVTT, or an MP4's timed text. */
    private static function isText(SubtitleTrack $track): bool
    {
        return $track->isTextSubtitles() || SubtitleFormat::fromExtension($track->getExtension())->isText();
    }

    /**
     * What an image-based subtitle waits for: Tesseract, while it cannot run, or else its English model,
     * while no model is installed.
     *
     * @return list<MissingNeed>
     */
    #[\Override]
    public function missingNeeds(): array
    {
        if (!$this->toolAvailability->isAvailable(ExternalTool::Tesseract)) {
            return [new MissingNeed(
                ExternalTool::Tesseract->value,
                rtrim($this->toolAvailability->unavailableReason(ExternalTool::Tesseract), '.'),
                $this->toolAvailability->isNotInstalled(ExternalTool::Tesseract) ? self::INSTALL_TESSERACT : ToolAvailability::FIX_HINT,
            )];
        }

        return $this->readingModels() === [] ? [new MissingNeed(self::MODEL_NEED, self::MODEL_NOT_INSTALLED, OcrModelSet::English->installStep())] : [];
    }

    /**
     * The files whose every undetermined subtitle track is a PGS, VobSub, or DVB track, from the
     * tracks MediaInfo stored, because only Tesseract reads the language of such a track. A file with
     * an undetermined text track, or with none undetermined, is left to its run.
     */
    #[\Override]
    public function filesWaitingFor(array $paths, array $missing): array
    {
        $key = $missing[0]->key ?? '';
        $stored = $key === '' ? null : $this->storedTracks->byPaths($paths)->log($this->resultHandler, __METHOD__);
        if ($stored === null || $stored->isFailure()) {
            return [];
        }
        $waiting = [];
        foreach ($stored->getValue() as $path => $tracks) {
            $undetermined = array_filter($tracks, static fn(array $track): bool => LanguageTagChecker::isUntagged($track['language']));
            if ($undetermined !== [] && array_all($undetermined, static fn(array $track): bool => \in_array($track['format'], ['PGS', 'VobSub', 'DVB Subtitle'], true))) {
                $waiting[$path] = $key;
            }
        }

        return $waiting;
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
        // FfmpegProcessor is a container singleton, so the next task finds its own default.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->cleanup();
        $this->mkvPropEditProcessor->clearTrackArguments();
    }

    /**
     * The installed models Tesseract reads an image-based subtitle's language with, or none while
     * Tesseract cannot run, so a picture track is read only where it can be.
     *
     * @return list<OcrModel>
     */
    private function readingModels(): array
    {
        if (!$this->toolAvailability->isAvailable(ExternalTool::Tesseract)) {
            return [];
        }

        return array_values(array_filter(array_map($this->ocrModelCatalog->model(...), $this->ocrModels->installedCodes())));
    }

    /**
     * Extracts the undetermined text tracks and the picture tracks Tesseract can read, and reads the
     * language of each.
     *
     * @param list<OcrModel> $models The installed models a picture track is read with.
     * @return Result<array{set: array<int, array{track: SubtitleTrack, code: string}>, unsure: list<string>, leftOut: list<string>}>
     *         `set` holds each track a language is set on, by its stream order, with its
     *         two-letter code, and `unsure` and `leftOut` a line for each track left as it is
     */
    private function readLanguages(TaskRunFile $taskRunFile, SubtitleTrackCollection $texts, SubtitleTrackCollection $pictures, array $models): Result
    {
        // Only these tracks are extracted, so the cleanup removes exactly what was written.
        $tracks = new SubtitleTrackCollection([...$texts, ...$pictures]);
        $taskRunFile->setItemDataValue('tracks', $tracks);
        // The failure is returned with this as its cause and logged once, where the run logs what
        // the task returns, so the Events page shows it once.
        $extracted = $this->extractor->extract($taskRunFile, $tracks);
        if ($extracted->isFailure()) {
            return Result::dependencyFailure('Could not extract the subtitles')->withCause($extracted);
        }

        $chosen = $this->taskRunOptions->getList('languages', self::DEFAULT_LANGUAGES);
        $set = [];
        $unsure = [];
        $leftOut = [];
        foreach ($tracks as $track) {
            if (in_array($track, $pictures->toArray(), true) && $models !== []) {
                $sample = $this->pictureOcr->sample($track->getSubtitleFile()->getRealPath(), $models, self::PICTURE_SAMPLE_CUES, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
                if ($sample->isFailure()) {
                    return Result::commandFailure("Could not read the image-based subtitle track\n" . self::trackName($track))->withCause($sample);
                }
                $text = $sample->getValue()['text'];
                $cueTexts = $sample->getValue()['texts'] ?? [];
            } else {
                $cues = $this->cueListLoader->fromPath($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__);
                if ($cues->isFailure()) {
                    return Result::parsingFailure("Could not read the subtitle track\n" . self::trackName($track))->withCause($cues);
                }
                $text = LanguageTagChecker::cueText($cues->getValue());
                $cueTexts = array_map(static fn(Cue $cue): string => $cue->text, $cues->getValue()->cues);
            }
            $check = $this->languageTagChecker->check($text, LanguageTagChecker::UNDETERMINED_TAG);
            $detection = $check->detection;
            if ($check->verdict !== LanguageTagVerdict::Untagged || $detection === null || $detection->language === null) {
                $unsure[] = $this->unsureLine($track, $detection);
                continue;
            }
            $code = strtolower($detection->language);
            [$other, $named] = $this->languageTagChecker->cuesInAnotherLanguage($cueTexts, $detection->language);
            if ($other * self::MIXED_CUES_DENOMINATOR > $named) {
                $unsure[] = self::trackName($track) . ': Tabularr is not sure which language the text is in, because another language holds more than a third of its cues. It reads most like ' . $this->languageName($code) . '.';
                continue;
            }
            if ($chosen !== [] && !$this->languageMatcher->matches($code, $chosen)) {
                $leftOut[] = self::trackName($track) . ' reads as ' . $this->languageName($code) . NameMark::fromStars(', which is not in *Languages to Set*.');
                continue;
            }
            $this->logger->verbose(self::trackName($track) . ' reads as ' . $this->languageName($code) . ', confidence ' . (int) round($detection->confidence * 100) . '%.', LogCategory::forClass(self::CATEGORY));
            $set[$track->getStreamOrder() ?? $track->getId()] = ['track' => $track, 'code' => $code];
        }

        return Result::successWithArray(['set' => $set, 'unsure' => $unsure, 'leftOut' => $leftOut]);
    }

    /** The line that names a track Tabularr is not sure of, why, and the language it reads most like. */
    private function unsureLine(SubtitleTrack $track, ?LanguageDetection $detection): string
    {
        $reason = $detection === null ? 'there is no text to read' : $detection->evidence->whyUnsure();
        $likely = $detection?->nameableLanguage();

        return self::trackName($track) . ': Tabularr is not sure which language the text is in, because ' . $reason . '.'
            . ($likely === null ? '' : ' It reads most like ' . $this->languageName(strtolower($likely)) . '.');
    }

    /**
     * The skip of a video none of whose undetermined tracks takes a language: the cause every track
     * gives, or the count of tracks and causes with a line for each, and where a person sets the
     * language, unless every track reads as a language Languages to Set leaves out.
     *
     * @param non-empty-list<SkipNote> $notes
     * @return Result<ProcessOutcome>
     */
    private function nothingSet(bool $onlyLeftOut, array $notes): Result
    {
        $skip = TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes);
        if (!$onlyLeftOut) {
            $skip = $skip->withDetail(FileReportDetail::text(NameMark::fromStars('To choose a language, select the video and open *Edit Tracks*.')));
        }

        return ItemResult::skipped($skip, 'No subtitle track language was set.', $onlyLeftOut ? LogLevel::Verbose : LogLevel::Info);
    }

    /**
     * The note of an image-based subtitle Tesseract would read: Tesseract is not installed, cannot run, or
     * has no model, each with the step a person takes.
     */
    private function waitsForTesseract(string $line): SkipNote
    {
        if ($this->toolAvailability->isNotInstalled(ExternalTool::Tesseract)) {
            return new SkipNote(TaskSkip::of(self::TESSERACT_NOT_INSTALLED), $line, self::INSTALL_TESSERACT);
        }
        if (!$this->toolAvailability->isAvailable(ExternalTool::Tesseract)) {
            return new SkipNote(
                TaskSkip::of(self::TESSERACT_CANNOT_RUN)->withDetail(FileReportDetail::text($this->toolAvailability->unavailableReason(ExternalTool::Tesseract))),
                $line,
                ToolAvailability::FIX_HINT,
            );
        }

        return new SkipNote(TaskSkip::of(self::MODEL_NOT_INSTALLED), $line, OcrModelSet::English->installStep());
    }

    /**
     * What the run set, for the task monitor: one tag per track with the language it took, and a
     * line for each undetermined track it left as it is.
     *
     * @param array<int, array{track: SubtitleTrack, code: string}> $toSet
     * @param list<SkipNote> $notes
     */
    private function report(array $toSet, array $notes, bool $dryRun): FileReport
    {
        $verb = $dryRun ? 'Would set' : 'Set';
        $items = [];
        foreach ($toSet as $entry) {
            $items[] = ['text' => self::trackName($entry['track']) . ': ' . $this->languageName($entry['code'])];
        }
        $report = FileReport::summary($verb . ' the language of ' . CountFormatter::withNoun(count($items), 'subtitle track', 'subtitle tracks'))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Changed));
        foreach (SkipNote::details($notes) as $line) {
            $report = $report->withDetail($line);
        }

        return $notes === [] ? $report : $report->withDetail(FileReportDetail::text(NameMark::fromStars('To choose a language Tabularr left, select the video and open *Edit Tracks*.')));
    }

    /**
     * Sets each language in the file's header where it stands. The track properties are read
     * first and stored with the run, so File History can put them back.
     *
     * @param array<int, array{track: SubtitleTrack, code: string}> $toSet
     * @return Result<null>
     */
    private function applyWithMkvPropEdit(TaskRunFile $taskRunFile, array $toSet): Result
    {
        $this->mkvPropEditProcessor->clearTrackArguments();
        $this->mkvPropEditProcessor->setIsDryRun(false);
        // Finalizing records the edit, so MediaInfo is read again for a file whose header
        // changed. The processor is a container singleton, so the value is set rather than
        // inherited from the task before.
        $this->mkvPropEditProcessor->setFinalize(true);
        foreach ($toSet as $streamOrder => $entry) {
            // mkvpropedit numbers tracks from 1 in file order, which mkvmerge numbers from 0.
            $this->mkvPropEditProcessor->setTrackLanguage(MkvPropEditProcessor::trackKey($entry['track']->getUid(), $streamOrder + 1), $entry['code']);
        }

        $before = $this->trackPropertyRecorder->read($taskRunFile->getRealPath());
        if ($before->isFailure()) {
            $this->mkvPropEditProcessor->clearTrackArguments();

            return Result::commandFailure('Could not read the track properties before the edit')->withCause($before);
        }
        $applied = $this->mkvPropEditProcessor->applyTrackProperties($taskRunFile)->log($this->resultHandler, __METHOD__);
        // A hard-linked file the policy skips goes up as the deferral it is.
        if ($applied->isFileInUseNoOp()) {
            return $applied;
        }
        if ($applied->isFailure()) {
            return MatroskaHeaderKeeper::failureOf('Could not write the subtitle track languages', $applied);
        }
        /** @var array<array-key, array<string, bool|string|null>> $properties */
        $properties = $before->getValue();
        $this->trackPropertyRecorder->recordEdit($taskRunFile, $properties);

        return Result::success();
    }

    /**
     * Copies the file with FFmpeg, its streams as they are and each language set, and installs
     * the copy in the original's place, for the containers mkvpropedit cannot edit.
     *
     * @param array<int, array{track: SubtitleTrack, code: string}> $toSet
     * @return Result<null>
     */
    private function applyWithFfmpeg(TaskRunFile $taskRunFile, array $toSet): Result
    {
        $this->ffmpegProcessor->setIsDryRun(false);
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setFinalize(false);
        $languages = [];
        foreach ($toSet as $streamOrder => $entry) {
            $languages[$streamOrder] = MovTrackLimits::languageCode($entry['code'], $taskRunFile->getExtension(), $this->languageUtils) ?? $entry['code'];
        }

        $updated = $this->ffmpegProcessor->updateTrackLanguages($taskRunFile, $languages)->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return Result::commandFailure('Could not write the subtitle track languages')->withCause($updated);
        }
        $finalized = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalized->isFailure()) {
            return Result::commandFailure('Could not install the edited file')->withCause($finalized);
        }

        return Result::success();
    }

    private function isMatroska(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }

    /**
     * A track as the result names it, by its place among the video's subtitles, such as
     * "Subtitle 2", as Name Tracks from MediaInfo names tracks, because mkvmerge and FFmpeg number
     * a track differently.
     */
    private static function trackName(SubtitleTrack $track): string
    {
        return 'Subtitle ' . (($track->getSourceKindOrder() ?? $track->getId()) + 1);
    }

    /** The format of an image-based subtitle as a person knows it, such as PGS for a track mkvmerge writes as a SUP file. */
    private static function pictureFormat(SubtitleTrack $track): string
    {
        return match (strtolower($track->getExtension())) {
            'sup' => 'PGS',
            'sub', 'idx' => 'VobSub',
            default => PictureSubtitleExtractor::isDvb($track) ? 'DVB' : strtoupper($track->getExtension()),
        };
    }

    /** The name of a two-letter language, such as English for en, or the code when Tabularr knows no name. */
    private function languageName(string $code): string
    {
        return $this->languageUtils->getNameFromIso2($code) ?? $code;
    }
}
