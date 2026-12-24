<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\FileTypeService;
use App\Core\Files\ProducedFile;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\Core\ValueCatalog;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\TracksLeftOut;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\HeldOutput;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingFfmpeg;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\VobSubIndex;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SubtitleEmbedPlanAdmission;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;

/**
 * Embeds adjacent subtitle files into a video and installs a new version.
 * MP4 output keeps its container unless conversion to MKV is enabled.
 * Sidecar names provide the track language and flags. An Edit Subtitles run carries a
 * {@see SubtitleEmbedPlan} that names the files and their languages, and the plan replaces
 * the search beside the video and the language and format lists.
 *
 * A VobSub `.idx` holds a track for each of its languages, and each of them is a sidecar of its own
 * here, with its language, title, and flags. One whose language a run leaves out stays in the
 * files, so the `.idx` and its `.sub` leave the folder only once the video holds every track of them.
 *
 * @phpstan-type Sidecar array{path: string, extension: string, language: string, forced: bool, hearing: bool, companion: string, track: int|null, of: int, pictures: int|null, languageResolution?: string}
 *
 * @return Result<ProcessOutcome>
 */
#[Task(
    key                : '22da6dcb',
    label              : 'Embed Subtitles',
    writesFiles        : true,
    schedulable        : Schedulable::Yes,
    triggerable        : Triggerable::Yes,
    description        : 'Subtitle files beside an MKV, MP4, or M4V video are embedded in it. Tracks take their language from the filename, with an optional language for files whose names have none.',
    changeVerb         : 'embedded',
    icon               : 'fa-right-to-bracket',
    category           : 'subtitles',
    defaults           : [
        'languages'               => self::DEFAULT_LANGUAGES,
        'subtitle_extensions'                => self::DEFAULT_SUBTITLE_EXTENSIONS,
        'track_titles'            => self::DEFAULT_TRACK_TITLES,
        'unnamed_subtitles'       => self::DEFAULT_UNNAMED_SUBTITLES,
        'unnamed_subtitle_language' => self::DEFAULT_UNNAMED_SUBTITLE_LANGUAGE,
        'keep_existing_subtitles' => self::DEFAULT_KEEP_EXISTING_SUBTITLES,
        'keep_subtitle_files'     => self::DEFAULT_KEEP_SUBTITLE_FILES,
        'clean_subtitle_text'     => self::DEFAULT_CLEAN_SUBTITLE_TEXT,
        'convert_to_mkv'          => self::DEFAULT_CONVERT_TO_MKV,
        'include_extensions'           => self::DEFAULT_TARGET_EXTS,
        'skip_processed'          => false,
        'cleaning_languages'            => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
    ],
    optionsSchema      : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Subtitle Languages to Embed',
            'description' => 'Only subtitle files with one of these languages are embedded, including languages assigned by ' . NameMark::OPEN . 'Missing Subtitle Language' . NameMark::CLOSE . '. '
                . 'A VobSub file that holds several languages gives only the tracks in these languages, and stays beside the video while it holds another one. '
                . 'Leave blank to embed every subtitle file.',
            'heading'     => 'Subtitle Files',
        ],
        [
            'key'         => 'subtitle_extensions',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::Extension,
            'label'       => 'Subtitle Formats to Embed',
            'description' => 'Only subtitle files with these extensions are embedded. '
                . 'Blank accepts every supported format; an MP4 or M4V video keeps text subtitles only unless ' . NameMark::OPEN . 'Convert Video to MKV' . NameMark::CLOSE . ' is enabled.',
            'heading'     => 'Subtitle Files',
        ],
        ['key' => 'keep_existing_subtitles', 'type' => 'checkbox', 'label' => 'Keep Existing Subtitle Tracks',
            'description' => 'The video keeps its current subtitle tracks alongside the new tracks. '
                . 'When the option is off, the new tracks replace every subtitle track in the video.', 'heading' => 'Existing Subtitles'],
        ['key' => 'keep_subtitle_files', 'type' => 'checkbox', 'label' => 'Keep Embedded Subtitle Files',
            'description' => 'The subtitle files stay beside the video after embedding. When the option is off, they move to the trash, except a VobSub file with a language that was not embedded.',
            'heading' => 'Existing Subtitles'],
        ['key' => 'clean_subtitle_text', 'type' => 'checkbox', 'label' => 'Clean New Subtitle Tracks',
            'description' => 'Text subtitles are cleaned as they are embedded, and the files beside the video keep their text. '
                . 'Image subtitles are embedded as they are.', 'heading' => 'Cleaning'],
        ['key' => 'convert_to_mkv', 'type' => 'checkbox', 'label' => 'Convert Video to MKV',
            'description' => 'Non-MKV videos selected by the extension filter become MKV when subtitles are embedded. When this is off, an MP4 or M4V video keeps its container and takes text subtitles only.',
            'heading' => 'Output'],
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Cleaning'],
        ['key' => 'unnamed_subtitles', 'type' => 'select', 'label' => 'Missing Subtitle Language',
            'options' => [
                ['value' => 'undetermined', 'label' => 'Undetermined'],
                ['value' => 'detect', 'label' => 'Detect from Text'],
                ['value' => 'set', 'label' => 'Set Language'],
            ],
            'description' => 'The language a subtitle file gets when its name carries none. ' . NameMark::OPEN . 'Detect from Text' . NameMark::CLOSE . ' uses the language its text reads as, '
                . 'and leaves the file undetermined when the text is too short or unclear. A language in the name always wins. '
                . 'A VobSub file takes the language it names itself, and ' . NameMark::OPEN . 'Set Language' . NameMark::CLOSE . ' replaces it only in a file with one language.', 'heading' => 'Tracks'],
        ['key' => 'unnamed_subtitle_language', 'type' => 'tag-input', 'suggest' => ValueCatalog::SubtitleLanguage,
            'label' => 'Language to Set',
            'description' => 'When ' . NameMark::OPEN . 'Missing Subtitle Language' . NameMark::CLOSE . ' is ' . NameMark::OPEN . 'Set Language' . NameMark::CLOSE . ', every subtitle file whose name carries no language gets this one.',
            'heading' => 'Tracks'],
        ['key' => 'track_titles', 'type' => 'checkbox', 'label' => 'Add Language Track Titles',
            'description' => 'Each embedded track is titled with its language, such as English or English (SDH). '
                . 'An undetermined language gets no title.', 'heading' => 'Tracks', 'folded' => true],
    ],
    mutatesFiles       : true,
    leavesDiscTreesWhole: true,
    stagesOutput       : true,
    stagedAdjustment   : new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It adds the subtitle files beside the video as tracks, so the output holds no choice a person could correct, and other files or languages are chosen in ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . '.',
    ]),
    resolvesSidecars   : false,
    planClass          : SubtitleEmbedPlan::class,
    // Required Extensions was MKV and MP4 before version 2, when Embed Subtitles took M4V. A preset
    // or schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes M4V too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 2, 'value' => ['mkv', 'mp4'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        'A video it converts to MKV' => [ExternalTool::MkvMerge],
        'An MP4 or M4V that keeps its container' => [ExternalTool::Ffmpeg],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    takesFilesOut: true,
    removesFilesTitle: 'Puts the subtitle files into the video as tracks and moves the files to the trash, unless ' . NameMark::OPEN . 'Keep Embedded Subtitle Files' . NameMark::CLOSE . ' is on. With ' . NameMark::OPEN . 'Convert Video to MKV' . NameMark::CLOSE . ' on, an MKV file also takes the place of the original video, which goes to the trash.',
)]
class EmbedSubtitles extends AbstractBatchProcessor implements TaskOptionValidator, ScheduleOptionGuard, TriggerOptionGuard
{
    use SkipsFilesOffThePlan;
    /**
     * A schedule may keep the embedded files only when every video ends as an MKV that keeps its
     * tracks, because only an MKV is checked for the tracks it already carries, and a kept file
     * beside any other video is embedded again on the next run.
     */
    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return self::embedsKeptFilesAgain($options)
            ? NameMark::fromStars('*Embed Subtitles* cannot run on a schedule with *Keep Embedded Subtitle Files* on, unless *Keep Existing Subtitle Tracks* and *Convert Video to MKV* are on too, because each run embeds the kept files again.')
            : null;
    }

    /**
     * Sonarr and Radarr call a trigger again for the same video at an upgrade and a rename, and
     * Bazarr once for each subtitle it saves beside it, so a trigger refuses the kept files for
     * the same reason and with the same exception as a schedule.
     */
    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return self::embedsKeptFilesAgain($options)
            ? 'Embed Subtitles cannot be started by a trigger with Keep Embedded Subtitle Files on, unless Keep Existing Subtitle Tracks and Convert Video to MKV are on too, because another app calls a trigger again for the same video, and each call embeds the kept subtitle files in it again.'
            : null;
    }

    /**
     * Whether a second run would embed the kept subtitle files again: the files stay beside the
     * video, and the video does not end as an MKV whose carried tracks the run checks first.
     *
     * @param array<string, mixed> $options
     */
    private static function embedsKeptFilesAgain(array $options): bool
    {
        $keepsFiles = Cast::toBool($options['keep_subtitle_files'] ?? self::DEFAULT_KEEP_SUBTITLE_FILES);
        $checksCarried = Cast::toBool($options['keep_existing_subtitles'] ?? self::DEFAULT_KEEP_EXISTING_SUBTITLES)
            && Cast::toBool($options['convert_to_mkv'] ?? self::DEFAULT_CONVERT_TO_MKV);

        return $keepsFiles && !$checksCarried;
    }

    public const array DEFAULT_TARGET_EXTS = VideoContainers::EMBED_INTO;

    #[SkipReason(when: 'The file is not a video, such as a subtitle a run on a folder picks up when its file types include one.')]
    private const string NOT_A_VIDEO = 'This task processes video files only';

    #[SkipReason(when: 'The video is not an MKV, an MP4, or an M4V, and *Convert Video to MKV* is off.')]
    private const string KEEPS_NO_CONTAINER = 'Only MKV, MP4, and M4V can keep their container. Turn on *Convert Video to MKV* for this video';

    #[SkipReason(when: 'No subtitle file of a format in *Subtitle Formats to Embed* is beside the video under its name, or a run from *Edit Subtitles* planned none.')]
    private const string NO_SUBTITLE_FILE = 'No subtitle file beside the video shares its name';

    #[SkipReason(when: 'The video is an MP4 or an M4V, *Convert Video to MKV* is off, and every subtitle file beside it that the languages allow is an image format, such as PGS or VobSub.')]
    private const string MP4_TEXT_ONLY = 'An MP4 or M4V video takes text subtitles only. Turn on *Convert Video to MKV* to embed image subtitles';

    #[SkipReason(when: '*Subtitle Languages to Embed* is blank, every subtitle file beside the video is left out, and the files give different reasons, such as a VobSub index whose .sub is missing and one that names no picture. A line for each file says which. Where every file gives the same reason, that reason is the result instead.', blocked: true)]
    private const string NONE_EMBEDDABLE = '{count} subtitle files beside the video cannot be embedded, for {reasons} different reasons';

    #[SkipReason(when: '*Subtitle Languages to Embed* is blank, and every subtitle file beside the video is a VobSub index without the .sub file of the same name, which holds its pictures. A line for each file names it.', blocked: true)]
    private const string INDEX_WITHOUT_SUB = 'A VobSub index has no .sub file beside it';

    #[SkipReason(when: '*Subtitle Languages to Embed* is blank, and every subtitle file beside the video is a VobSub index that names no picture, so it has nothing to embed. A line for each file names it.', blocked: true)]
    private const string INDEX_WITHOUT_PICTURE = 'A VobSub index names no picture';

    #[SkipReason(when: 'No subtitle file beside the video has a language of *Subtitle Languages to Embed*, with *Missing Subtitle Language* giving a language to the files whose names carry none.')]
    private const string NO_LANGUAGE_MATCHES = 'No subtitle file beside the video has a language matching {languages}';

    #[SkipReason(when: 'An MKV already carries every subtitle the run would embed: a track of the same format, language, and forced flag with as many cues, or with as many pictures for a VobSub file. The details name the files. The run looks for them when *Keep Embedded Subtitle Files* and *Keep Existing Subtitle Tracks* are on, and for a VobSub file with several languages also when *Keep Embedded Subtitle Files* is off, because such a file stays beside the video while a language of it is left out.')]
    private const string ALREADY_EMBEDDED = 'The video already carries every subtitle this run would embed';

    #[SkipReason(when: 'An MKV already carries some of the subtitle files beside it, *Subtitle Languages to Embed* is blank, and the others cannot be embedded, such as a VobSub index whose .sub is missing. A line for each reason names its files. Where every file gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_FOR_REASONS = '{count} subtitle files beside the video were not embedded, for {reasons} different reasons';

    #[SkipReason(when: 'No subtitle file beside the video has a language of *Subtitle Languages to Embed* in its name, with *Missing Subtitle Language* at *Undetermined*. The reason gives a name that would match.')]
    private const string NOT_NAMED_FOR = 'No subtitle file beside the video is named for {languages}. The language goes in the name, such as {example}';

    public function __construct(
        Config                                  $config,
        LoggerInterface                         $logger,
        ResultHandler                           $resultHandler,
        private readonly SidecarSubtitleScanner $sidecarScanner,
        private readonly SubtitleTrackFactory   $subtitleTrackFactory,
        private readonly TaskRunFileFactory       $taskRunFileFactory,
        private readonly SubtitleEmbedderUsingMkvMerge $embedder,
        private readonly SubtitleEmbedderUsingFfmpeg $ffmpegEmbedder,
        private readonly FileInstaller          $fileInstaller,
        // The app's own scratch space, for the sidecar about to be consumed. It is an input
        // to mkvmerge and is deleted either way, so it never has to be on the media's
        // filesystem. The embedded video is an output, and the embedder that writes it
        // takes its own path from OutputTempPathProvider.
        private readonly TempPathProvider       $tempPathProvider,
        private readonly TrashPathProvider      $trashPathProvider,
        private readonly SubtitleFileReader     $subtitleFileReader,
        private readonly SubtitleCleaner        $subtitleCleaner,
        private readonly TaskRunOptions         $taskRunOptions,
        private readonly FileTransfer           $fileTransfer,
        private readonly LanguageUtils          $languageUtils,
        private readonly SubtitleEmbedPlanAdmission $planAdmission,
        private readonly LanguageMatcher        $languageMatcher,
        private readonly CueListLoader          $cueListLoader,
        private readonly TextLanguageDetector   $languageDetector,
        private readonly MediaInfoService       $mediaInfo,
        private readonly ExtensionGroupService  $extensionGroupService,
        private readonly SubtitleContentHash    $contentHash,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The sidecar languages to embed. Blank embeds every sidecar, including one whose name
     * carries no language.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGES = [];

    /**
     * The sidecar extensions to look for. It is a list, like every other `tag-input`
     * default. {@see listOption()} also accepts a comma-separated string, because an API call
     * or a webhook query may send `srt,ass`.
     *
     * @var list<string>
     */
    public const array DEFAULT_SUBTITLE_EXTENSIONS = ['srt', 'ass', 'sup'];

    /** What a person does with a video whose conversion loses a track, which this task leaves as it is. */
    private const string CONVERT_FIRST = 'Run ' . NameMark::OPEN . 'Convert to MKV' . NameMark::CLOSE . ' on this video instead. Its MKV waits in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' for you to check, '
        . 'and once you accept it, the subtitles can be embedded into it.';

    public const bool DEFAULT_TRACK_TITLES = true;
    public const bool DEFAULT_KEEP_EXISTING_SUBTITLES = true;
    public const bool DEFAULT_KEEP_SUBTITLE_FILES = false;
    public const bool DEFAULT_CLEAN_SUBTITLE_TEXT = false;
    public const bool DEFAULT_CONVERT_TO_MKV = false;
    public const string DEFAULT_UNNAMED_SUBTITLES = 'undetermined';
    public const array DEFAULT_UNNAMED_SUBTITLE_LANGUAGE = [];

    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        if (($options['unnamed_subtitles'] ?? self::DEFAULT_UNNAMED_SUBTITLES) !== 'set') {
            return null;
        }

        return count(self::listValues($options['unnamed_subtitle_language'] ?? self::DEFAULT_UNNAMED_SUBTITLE_LANGUAGE)) === 1
            ? null : NameMark::fromStars('*Set Language* requires exactly one *Language to Set*.');
    }

    /**
     * The sidecar formats mkvmerge reads, which a blank `subtitle_extensions` stands for: every
     * format {@see SubtitleFormat::canEmbed()} names, and USF, which mkvmerge reads too and no
     * format of the Subtitle Manager names. A requested extension outside it is dropped, because
     * one unreadable input fails the whole mux. A VobSub `.sub` is never listed, because it is
     * embedded through its `.idx`. Only a text file is transcoded to UTF-8, which
     * {@see SubtitleFormat::textFileExtensions()} names, because transcoding a bitmap sidecar would
     * corrupt it.
     *
     * @return list<string>
     */
    public static function embeddableExtensions(): array
    {
        return [...SubtitleFormat::embeddableExtensions(), 'usf'];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $sourceExtension = strtolower($taskRunFile->getExtension());
        if (FileTypeService::getCategory($sourceExtension) !== FileTypeService::CATEGORY_VIDEO) {
            return $this->skippedItem(TaskSkip::of(self::NOT_A_VIDEO), LogCategory::forClass(self::class));
        }
        $convertToMkv = $this->optionEnabled('convert_to_mkv', self::DEFAULT_CONVERT_TO_MKV)
            && $sourceExtension !== 'mkv'
            && !$this->planAdmission->keepsContainer($realPath);
        if (!VideoContainers::has(VideoContainers::EMBED_INTO, $sourceExtension) && !$convertToMkv) {
            return $this->skippedItem(TaskSkip::of(self::KEEPS_NO_CONTAINER), LogCategory::forClass(self::class));
        }
        // A video of the MP4 family that stays one takes its text subtitles through FFmpeg.
        $keepsMp4 = VideoContainers::has(VideoContainers::MP4_FAMILY, $sourceExtension) && !$convertToMkv;

        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogCategory::forClass(self::class));
        }
        $planned = $this->planAdmission->sidecars($realPath);
        $found = $planned;
        if ($found === null) {
            $scanned = $this->sidecarScanner->scan($realPath, $this->resolveExts())->log($this->resultHandler, __METHOD__);
            if ($scanned->isFailure()) {
                return Result::fileSystemFailure('Could not look for subtitle files beside the video')->withCause($scanned);
            }
            $found = $scanned->getValue();
        }
        if ($found === []) {
            return $this->skippedItem(TaskSkip::of(self::NO_SUBTITLE_FILE), LogCategory::forClass(self::class));
        }

        $languages = $planned === null ? $this->listOption('languages', self::DEFAULT_LANGUAGES) : [];
        $sidecars = [];
        $leftOut = [];
        // Why each file that gives no track was left, which names the cause when every file is left.
        $leftNotes = [];
        // Whether an image subtitle in a language the run asks for was left, because an MP4 cannot hold it.
        $imageLeft = false;
        foreach ($this->sidecarScanner->orderSrtLast($found) as $sidecar) {
            if ($keepsMp4 && !in_array($sidecar['extension'], SubtitleFormat::textFileExtensions(), true)) {
                $this->logger->info('Not embedded in MP4 because this subtitle format is not text: ' . LogText::name(basename($sidecar['path'])), LogCategory::forClass(self::class));
                // A file that names no language counts too, because a VobSub index names its languages inside.
                $imageLeft = $imageLeft || $sidecar['language'] === '' || $this->matchesLanguage($sidecar['language'], $languages);
                continue;
            }
            $companion = $sidecar['extension'] === 'idx' ? $this->vobSubCompanion($sidecar['path']) : '';
            if ($companion === null) {
                $this->logger->info('Not embedded, because a VobSub index needs its .sub beside it: ' . LogText::name(basename($sidecar['path'])), LogCategory::forClass(self::class));
                $leftNotes[] = self::leftNote(TaskSkip::of(self::INDEX_WITHOUT_SUB), basename($sidecar['path']) . ' has no .sub file of the same name beside it.');
                continue;
            }
            $tracks = $this->tracksOf($sidecar + ['companion' => $companion], $planned === null, $languages);
            if ($tracks->isFailure()) {
                return $tracks;
            }
            // With every language asked for, an index gives no track only when it names no picture,
            // because one whose languages cannot be read fails the video instead.
            if ($tracks->getValue() === [] && $languages === []) {
                $leftNotes[] = self::leftNote(TaskSkip::of(self::INDEX_WITHOUT_PICTURE), basename($sidecar['path']) . ' names no picture, so it has nothing to embed.');
            }
            foreach ($tracks->getValue() as $track) {
                if ($this->matchesLanguage($track['language'], $languages)) {
                    $sidecars[] = $track;
                } elseif ($track['of'] > 1) {
                    $leftOut[$track['path']][] = $track;
                }
            }
        }
        // A file none of whose languages is asked for is left alone as any other file is.
        $leftOut = array_intersect_key($leftOut, array_flip(array_column($sidecars, 'path')));
        if ($sidecars === []) {
            if ($imageLeft) {
                return $this->skippedItem(TaskSkip::of(self::MP4_TEXT_ONLY), LogCategory::forClass(self::class));
            }
            $skip = match (true) {
                $languages === [] => TaskSkip::fromNotes(self::NONE_EMBEDDABLE, $leftNotes),
                $this->taskRunOptions->get('unnamed_subtitles', self::DEFAULT_UNNAMED_SUBTITLES) !== self::DEFAULT_UNNAMED_SUBTITLES
                    => TaskSkip::of(self::NO_LANGUAGE_MATCHES, languages: $this->languageList($languages)),
                default => TaskSkip::of(
                    self::NOT_NAMED_FOR,
                    languages: $this->languageList($languages),
                    example: pathinfo($realPath, PATHINFO_FILENAME) . '.en.srt',
                ),
            };
            return $this->skippedItem($skip, LogCategory::forClass(self::class));
        }

        // A file kept beside the video after an earlier embed is not embedded twice. A run
        // from Edit Subtitles chose its files, so it embeds what it chose.
        $carried = [];
        if ($planned === null && $sourceExtension === 'mkv') {
            [$sidecars, $carried, $leftOut] = $this->withoutCarried($taskRunFile, $sidecars, $leftOut);
            if ($sidecars === []) {
                $embedded = $this->carriedDetail($carried);
                // With languages named, a file left for a cause of its own is one the run may not have asked for.
                $skip = TaskSkip::fromNotes(
                    self::LEFT_FOR_REASONS,
                    [new SkipNote(TaskSkip::of(self::ALREADY_EMBEDDED)->withDetail($embedded), $embedded), ...($languages === [] ? $leftNotes : [])],
                    count: count(array_unique(array_column($carried, 'path'))) + count($leftNotes),
                );
                foreach ($this->leftOutDetails($leftOut) as $detail) {
                    $skip = $skip->withDetail($detail);
                }

                return $this->skippedItem($skip, LogCategory::forClass(self::class));
            }
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile, $convertToMkv ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        // A new name the Long Name Handling mode refuses skips the file in the batch processor,
        // which finds the refusal in the cause.
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the edited file')->withCause($planned);
        }

        // Check for a dry run before transcoding, because the encoding fix below writes
        // temp files.
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report($this->embeddedReport($sidecars, $carried, $leftOut, $convertToMkv, true))->build());
        }

        // The embed happens from here, so the video is claimed for the whole mux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // Build the collection, transcoding a non-UTF-8 text sidecar to a UTF-8 temp copy
        // first. mkvmerge muxes text as it stands, so a CP1252 .srt would embed mojibake. A
        // bitmap format such as .sup is never transcoded. The temps are cleaned up after
        // the embed.
        $cleanText = $this->optionEnabled('clean_subtitle_text', self::DEFAULT_CLEAN_SUBTITLE_TEXT);
        $titled = $this->optionEnabled('track_titles', self::DEFAULT_TRACK_TITLES);

        $collection = new SubtitleTrackCollection();
        $tempSidecars = [];
        foreach ($sidecars as $sidecar) {
            $embedPath = $this->prepareSidecar($sidecar['path'], $sidecar['extension'], $cleanText);
            if ($embedPath !== $sidecar['path']) {
                $tempSidecars[] = $embedPath;
            }
            $track = $this->subtitleTrackFactory->create();
            $track->setSubtitleFile($this->taskRunFileFactory->createSubtitleFile($embedPath));
            $track->setExtension($sidecar['extension']);
            $track->setFileTrackId($sidecar['track']);
            $track->setTextSubtitles(true);
            if ($sidecar['language'] !== '') {
                $track->setLanguage($sidecar['language']);
            } elseif (!isset($sidecar['languageResolution'])) {
                $this->logger->verbose('No language in the name of ' . LogText::name(basename($sidecar['path'])) . ', so it embeds as undetermined.', LogCategory::forClass(self::class));
            }
            $track->setForced($sidecar['forced']);
            $track->setHearingImpaired($sidecar['hearing']);
            $title = $titled ? $this->trackTitle($sidecar['language'], $sidecar['forced'], $sidecar['hearing']) : '';
            $track->setTitle($title);
            $collection->add($track);
        }

        $keepExisting = $this->optionEnabled('keep_existing_subtitles', self::DEFAULT_KEEP_EXISTING_SUBTITLES);
        $embedResult = (
            $keepsMp4
            ? $this->ffmpegEmbedder->embed($taskRunFile, $collection, $keepExisting, true)
            : $this->embedder->embed($taskRunFile, $collection, $keepExisting)
        )->log($this->resultHandler, __METHOD__);
        // mkvmerge lists the tracks of the files it was given, before the copies among them go.
        $added = $convertToMkv && !$embedResult->isFailure()
            ? $this->embedder->addedTrackCount($collection)->log($this->resultHandler, __METHOD__)
            : null;
        // The transcode temps have served their purpose regardless of the outcome.
        foreach ($tempSidecars as $temp) {
            @unlink(WindowsLongPath::forPhp($temp));
        }
        if ($embedResult->isFailure()) {
            return Result::commandFailure('Could not embed the subtitles')->withCause($embedResult)->withCategory(LogCategory::forClass(self::class));
        }

        // Install the embedder's output as the new version. That records the
        // FileReplacement and the lineage is derived from it, so no fate output is
        // declared, because the contract forbids an install alongside a declared fate.
        // The path is carried up and never recomputed. An output temp name ends in a
        // random suffix, so the only thing that knows where the output is, is whatever
        // wrote it.
        $tempFile = Cast::toString($embedResult->getValue());
        $problem = ProducedFile::problem($tempFile, 'The output was not created or is empty.');
        if ($problem !== null) {
            return Result::commandFailure("Embed produced no output file\n" . $problem)->withCategory(LogCategory::forClass(self::class));
        }

        if ($added !== null) {
            $complete = $this->refuseLostTracks($taskRunFile, $tempFile, $added, $keepExisting);
            if ($complete->isFailure()) {
                @unlink(WindowsLongPath::forPhp($tempFile));

                return $complete;
            }
        }

        $note = $convertToMkv ? $this->embedder->leadNote($taskRunFile) : '';
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $tempFile, $convertToMkv ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the edited file')->withCause($installResult)->withCategory(LogCategory::forClass(self::class));
        }
        $replacement = $installResult->getValue();
        if (!$replacement instanceof FileReplacement) {
            return Result::unexpectedValueFailure('Install returned no file replacement')->withCategory(LogCategory::forClass(self::class));
        }
        $installedPath = $replacement->installedPath;
        $this->recordEmbeddedFiles($taskRunFile, $sidecars);
        $consumed = $this->optionEnabled('keep_subtitle_files', self::DEFAULT_KEEP_SUBTITLE_FILES) ? [] : self::consumedFiles($sidecars, $leftOut);
        $report = $this->embeddedReport($sidecars, $carried, $leftOut, $convertToMkv, false);
        $report = $note === '' ? $report : $report->withDetail(FileReportDetail::text($note));
        $held = $taskRunFile->takeHeldOutput();
        if ($held !== null) {
            return $this->staged($taskRunFile, $held, $consumed, $report);
        }

        // The consumed sidecars are now embedded, so they are trashed on disk and each is
        // declared TrashConsumed. The reconciler then soft-deletes its media_files row
        // immediately rather than waiting for the next scan. This is allowed alongside the
        // video install's recorded FileReplacement, and the declared path is the sidecar's
        // original location, used only to find its database row.
        $outcomeBuilder = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate();
        foreach ($consumed as $file) {
            $trashPath = $this->trashSidecar($this->consumedPathAfterInstall($file, $realPath, $installedPath));
            if ($trashPath !== null) {
                $outcomeBuilder->withOutput(new OutputFile($file, OutputKind::TrashConsumed, trashPath: $trashPath));
            }
        }
        $outcomeBuilder->report($report);

        $this->logger->info('Embedded ' . CountFormatter::withNoun(count($sidecars), 'subtitle', 'subtitles') . ' into ' . LogText::name(basename($installedPath)), LogCategory::forClass(self::class));

        return Result::successWithObject($outcomeBuilder->build());
    }

    /**
     * The files that go to the trash once the video holds them: each embedded file with its `.sub`,
     * without one that still holds a language the run left out.
     *
     * @param list<Sidecar> $sidecars
     * @param array<string, non-empty-list<Sidecar>> $leftOut
     * @return list<string>
     */
    private static function consumedFiles(array $sidecars, array $leftOut): array
    {
        $files = [];
        foreach (array_diff_key(array_column($sidecars, null, 'path'), $leftOut) as $sidecar) {
            array_push($files, ...array_values(array_filter([$sidecar['path'], $sidecar['companion']])));
        }

        return $files;
    }

    /**
     * The new video held for Staged Files, with each embedded file and the trash path Accept sends it
     * to. The files stay in the folder until then, and a file whose trash cannot be used stays for
     * good, as it does when the video is installed at once.
     *
     * @param list<string> $consumed
     * @return Result<ProcessOutcome>
     */
    private function staged(TaskRunFile $taskRunFile, HeldOutput $held, array $consumed, FileReport $report): Result
    {
        $files = [];
        foreach ($consumed as $path) {
            $trashFile = $this->trashPathProvider->getTrashFile($path, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($trashFile->isFailure()) {
                $this->logger->warning('The trash is unavailable, so the embedded subtitle file stays in place: ' . LogText::path($path)
                    . '. ' . $trashFile->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            $stamp = FileStamp::of($path);
            $files[] = new StagedFile(
                $path,
                $trashFile->getValue(),
                StagedFileRole::Archive,
                OutputKind::TrashConsumed,
                sourceSize: $stamp?->size,
                sourceMtime: $stamp?->mtime,
                sourceIdentity: $stamp?->identity,
                sourceEdges: StagedFile::edgesOf($stamp),
            );
        }
        $facts = EmbeddedTrackFacts::of($taskRunFile);
        $video = new StagedFile(
            $held->tempPath,
            $held->finalPath,
            StagedFileRole::Replacement,
            addedSubtitles: $facts->added,
            embeddedFiles: $facts->sidecars,
        );

        return Result::successWithObject(ProcessOutcome::staged($video, ...$files)->withReport($report));
    }

    /**
     * The languages of Subtitle Languages to Embed as a reason names them, such as "English or
     * undetermined", rather than the codes the option holds.
     *
     * @param list<string> $languages
     */
    private function languageList(array $languages): string
    {
        $names = array_filter(array_map($this->languageUtils->listedName(...), $this->languageUtils->listedLanguages($languages)), static fn(string $name): bool => $name !== '');

        return ListWords::joined(array_values(array_unique($names)), 'or');
    }

    /**
     * Refuses an MKV that holds fewer tracks than the video had, such as one made from a MOV whose
     * QuickTime subtitles mkvmerge cannot read. A conversion that would lose a track changes
     * nothing whatever Finished Output says, where Convert to MKV stages it for a person to review.
     *
     * @param Result<int> $added how many tracks the subtitle files add, without which nothing says that the MKV is complete
     * @return Result<mixed>
     */
    private function refuseLostTracks(TaskRunFile $taskRunFile, string $tempFile, Result $added, bool $keepsExisting): Result
    {
        $source = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        $output = $this->mediaInfo->getMediaInfoForPathInMemory($tempFile)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure() || $source->isFailure() || $output->isFailure()) {
            $unread = match (true) {
                $added->isFailure() => $added,
                $source->isFailure() => $source,
                default => $output,
            };

            return Result::dependencyFailure('Could not check the tracks of the MKV, so nothing was changed')
                ->withCause($unread)->withCategory(LogCategory::forClass(self::class));
        }
        // The tracks this run adds stand in the MKV beside those the video had, or replace them.
        $leftOut = TracksLeftOut::between(
            $source->getValue(),
            $output->getValue(),
            removedSubtitles: ($keepsExisting ? 0 : TracksLeftOut::subtitleTracks($source->getValue())) - $added->getValue(),
        );

        return $leftOut === ''
            ? Result::success()
            : Result::commandFailure("The MKV would hold fewer tracks than the video, so nothing was changed\n" . $leftOut . ' ' . self::CONVERT_FIRST)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tracks of a subtitle file, each as a sidecar of its own with the language it is embedded
     * in. A file of any format but VobSub is one track.
     *
     * A VobSub index gives each track its own language. The language of the file's name, or of a
     * plan, decides for an index with one language, as it does for any other file, and says nothing
     * of an index with several, because a name has room for one. The flags of the name are those of
     * every track. An index that names no picture has nothing to embed and gives no track.
     *
     * An index whose tracks cannot be listed fails the video before anything is written, because the
     * mux of it would fail as well. When its name says a language the run does not ask for, it gives
     * no track instead, so a broken file nobody asked for keeps no other file out of the video.
     *
     * @param array{path: string, extension: string, language: string, forced: bool, hearing: bool, companion: string} $sidecar
     * @param list<string> $languages
     * @return Result<list<Sidecar>>
     */
    private function tracksOf(array $sidecar, bool $resolvesLanguage, array $languages): Result
    {
        $file = $sidecar + ['track' => null, 'of' => 1, 'pictures' => null];
        if ($sidecar['extension'] !== 'idx') {
            return Result::successWithArray([$resolvesLanguage ? $this->withLanguage($file) : $file], 'A file with one track.', LogLevel::Debug);
        }

        $index = @file_get_contents(WindowsLongPath::forPhp($sidecar['path']));
        $pictures = $index === false ? [] : VobSubIndex::pictureCounts($index);
        if ($index !== false && $pictures === [] && VobSubIndex::isIndex($index)) {
            $this->logger->info('Not embedded, because the VobSub index names no picture: ' . LogText::name(basename($sidecar['path'])), LogCategory::forClass(self::class));

            return Result::successWithArray([], 'A VobSub file with no picture.', LogLevel::Debug);
        }
        $listed = $this->embedder->tracksIn($sidecar['path'])->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure() && !$this->matchesLanguage(($resolvesLanguage ? $this->withLanguage($file) : $file)['language'], $languages)) {
            $this->logger->info('Not embedded, because no language of the file is one to embed, as far as its name says: ' . LogText::name(basename($sidecar['path'])), LogCategory::forClass(self::class));

            return Result::successWithArray([], 'A VobSub file that cannot be read and was not asked for.', LogLevel::Debug);
        }
        if ($listed->isFailure()) {
            return Result::commandFailure("Could not read the languages of a VobSub file, so nothing was changed\n" . LogText::name(basename($sidecar['path'])))
                ->withCause($listed)->withCategory(LogCategory::forClass(self::class));
        }
        $tracks = $listed->getValue();
        // The counts stand beside mkvmerge's tracks only when both lists name as many languages.
        $pictures = count($pictures) === count($tracks) ? $pictures : [];
        if (count($tracks) === 1) {
            $file['pictures'] = $pictures[0] ?? null;
            $namesItself = $file['language'] === '' && $tracks[0]['language'] !== ''
                && $this->taskRunOptions->get('unnamed_subtitles', self::DEFAULT_UNNAMED_SUBTITLES) !== 'set';
            if ($resolvesLanguage && $namesItself) {
                $file['language'] = $tracks[0]['language'];
            }

            return Result::successWithArray([$resolvesLanguage ? $this->withLanguage($file) : $file], 'A VobSub file with one language.', LogLevel::Debug);
        }

        return Result::successWithArray(array_map(
            static fn(array $track, int $index): array => ['language' => $track['language'], 'track' => $track['id'], 'of' => count($tracks), 'pictures' => $pictures[$index] ?? null] + $file,
            $tracks,
            array_keys($tracks),
        ), 'A VobSub file with several languages.', LogLevel::Debug);
    }

    /**
     * The sidecar with the language Missing Subtitle Language gives it, when it has none.
     *
     * @param Sidecar $sidecar
     * @return Sidecar
     */
    private function withLanguage(array $sidecar): array
    {
        if ($sidecar['language'] !== '') {
            return $sidecar;
        }
        [$sidecar['language'], $resolution] = $this->unnamedLanguage($sidecar['path'], $sidecar['extension']);
        if ($resolution !== '') {
            $sidecar['languageResolution'] = $resolution;
        }

        return $sidecar;
    }

    /**
     * Records each embedded track on the video's item data, in the order it was embedded, so the
     * check a person gave its file on this video moves into the track. The file is hashed here,
     * before it may go to the trash, as the New Subtitles page hashes it, with a VobSub index's
     * pictures, and one that cannot be read is recorded with no hash, which leaves its track a new
     * subtitle. No cue count is read, because the run parses no file it does not need, and mkvmerge
     * adds the tracks in this order after the video's own, so their order finds them.
     *
     * @param list<Sidecar> $sidecars
     */
    private function recordEmbeddedFiles(TaskRunFile $taskRunFile, array $sidecars): void
    {
        $facts = EmbeddedTrackFacts::of($taskRunFile);
        $hashes = [];
        foreach ($sidecars as $sidecar) {
            $hash = $hashes[$sidecar['path']] ??= $this->contentHash->ofFile($sidecar['path'])->log($this->resultHandler, __METHOD__);
            $language = $sidecar['language'] === '' ? '' : strtolower((string) $this->languageUtils->normalizeToIso2($sidecar['language']));
            $facts = $facts->withSidecar(new EmbeddedSidecar($sidecar['path'], $language, null, $hash->isFailure() ? '' : $hash->getValue(), $sidecar['of'] > 1));
        }
        $facts->recordOn($taskRunFile);
    }

    /**
     * Names the subtitles the run embeds, the ones the video carried already, the languages it left
     * out of a VobSub file, and any container conversion.
     *
     * @param list<Sidecar> $sidecars
     * @param list<Sidecar> $carried
     * @param array<string, non-empty-list<Sidecar>> $leftOut
     */
    private function embeddedReport(array $sidecars, array $carried, array $leftOut, bool $convertToMkv, bool $dryRun): FileReport
    {
        $report = $this->sidecarReport($sidecars, $convertToMkv, $dryRun);
        if ($carried !== []) {
            $report = $report->withDetail($this->carriedDetail($carried));
        }

        foreach ($this->leftOutDetails($leftOut) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }

    /** @param list<Sidecar> $carried */
    private function carriedDetail(array $carried): FileReportDetail
    {
        return FileReportDetail::text('Already embedded: ' . implode(', ', array_map(
            fn(array $sidecar): string => basename($sidecar['path']) . ($sidecar['of'] > 1 ? ' (' . $this->languageName($sidecar) . ')' : ''),
            $carried,
        )));
    }

    /**
     * One line for each VobSub file that keeps a language the run left out.
     *
     * @param array<string, non-empty-list<Sidecar>> $leftOut
     * @return list<FileReportDetail>
     */
    private function leftOutDetails(array $leftOut): array
    {
        $details = [];
        foreach ($leftOut as $path => $tracks) {
            $details[] = FileReportDetail::text(sprintf(
                'Left out of %s: %s. The file stays beside the video, because it holds %s.',
                basename((string) $path),
                implode(', ', array_unique(array_map($this->languageName(...), $tracks))),
                count($tracks) === 1 ? 'that language' : 'those languages',
            ));
        }

        return $details;
    }

    /**
     * The note of a subtitle file left for `$cause`, whose line names the file. The cause carries
     * the line too, so a report headed by the cause every file shares still names each file.
     */
    private static function leftNote(TaskSkip $cause, string $line): SkipNote
    {
        $detail = FileReportDetail::text($line);

        return new SkipNote($cause->withDetail($detail), $detail);
    }

    /** @param Sidecar $sidecar */
    private function languageName(array $sidecar): string
    {
        return $sidecar['language'] === '' ? 'Undetermined' : ($this->languageUtils->displayName($sidecar['language']) ?: $sidecar['language']);
    }

    /**
     * Splits the subtitles into those to embed and those the video already carries.
     *
     * A file is looked for in the video when it may be there from an earlier run: every file while
     * Keep Embedded Subtitle Files is on, and a VobSub file with several languages always, because
     * it stays beside the video while a language of it is left out. A run that replaces the video's
     * subtitle tracks writes every subtitle again, unless the video holds the ones it would
     * embed and no other, because such a file would otherwise be embedded again by every run.
     *
     * A language a run left out is looked for in the video too, because an earlier run may have
     * embedded it. While the run keeps the video's tracks, such a language is carried and not left
     * out, so the file goes to the trash once the video holds every language of it.
     *
     * @param list<Sidecar> $sidecars
     * @param array<string, non-empty-list<Sidecar>> $leftOut
     * @return array{0: list<Sidecar>, 1: list<Sidecar>, 2: array<string, non-empty-list<Sidecar>>}
     */
    private function withoutCarried(TaskRunFile $taskRunFile, array $sidecars, array $leftOut): array
    {
        $keepsExisting = $this->optionEnabled('keep_existing_subtitles', self::DEFAULT_KEEP_EXISTING_SUBTITLES);
        $keepsFiles = $this->optionEnabled('keep_subtitle_files', self::DEFAULT_KEEP_SUBTITLE_FILES);
        $mayBeCarried = static fn(array $sidecar): bool => !$keepsExisting || $keepsFiles || $sidecar['of'] > 1;
        if ($keepsExisting ? array_filter($sidecars, $mayBeCarried) === [] : $leftOut === []) {
            return [$sidecars, [], $leftOut];
        }
        $read = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [$sidecars, [], $leftOut];
        }
        /** @var MediaInfoRecord $record */
        $record = $read->getValue();
        $tracks = $record->textTracks;
        $embed = [];
        $carried = [];
        foreach ($sidecars as $sidecar) {
            $track = $mayBeCarried($sidecar) ? $this->trackHolding($tracks, $sidecar) : null;
            if ($track === null) {
                $embed[] = $sidecar;
            } else {
                $carried[] = $sidecar;
                unset($tracks[$track]);
            }
        }

        if (!$keepsExisting) {
            return $embed === [] && $tracks === [] ? [[], $carried, $leftOut] : [$sidecars, [], $leftOut];
        }
        $stillOut = [];
        foreach ($leftOut as $path => $languages) {
            foreach ($languages as $sidecar) {
                $track = $this->trackHolding($tracks, $sidecar);
                if ($track === null) {
                    $stillOut[$path][] = $sidecar;
                } else {
                    $carried[] = $sidecar;
                    unset($tracks[$track]);
                }
            }
        }

        return [$embed, $carried, $stillOut];
    }

    /**
     * The text track that holds this subtitle, or null: the same format, language, and forced
     * flag, the same SDH flag where the media information reports one, and as many lines, or as
     * many pictures for a VobSub track. mkvmerge records how many a track has, so a subtitle an
     * earlier run embedded matches its track, and another file of the same language almost never
     * does. A PGS file has no count to compare, so it is never matched.
     *
     * @param array<int, MediaInfoText> $tracks
     * @param Sidecar $sidecar
     */
    private function trackHolding(array $tracks, array $sidecar): ?int
    {
        $count = $sidecar['extension'] === 'idx' ? $sidecar['pictures'] : $this->cueCount($sidecar);
        if ($count === null) {
            return null;
        }
        $format = SubtitleFormat::fromExtension($sidecar['extension']);
        foreach ($tracks as $index => $track) {
            if ($track->elementCount !== $count || SubtitleFormat::fromMediaInfo($track->format, $track->codecId) !== $format
                || (bool) $track->forced !== $sidecar['forced']
                || ($track->serviceKind !== null && ServiceKind::contains($track->serviceKind, 'HI') !== $sidecar['hearing'])) {
                continue;
            }
            $language = (string) $track->language;
            $sameLanguage = $sidecar['language'] === ''
                ? TrackRemovalLanguages::isUntagged($language)
                : $this->languageMatcher->matches($language, [$sidecar['language']]);
            if ($sameLanguage) {
                return $index;
            }
        }

        return null;
    }

    /**
     * How many cues a text subtitle file has, or null for a file whose cues cannot be read.
     *
     * @param Sidecar $sidecar
     */
    private function cueCount(array $sidecar): ?int
    {
        if (!in_array($sidecar['extension'], SubtitleFormat::textFileExtensions(), true) || !CueListLoader::canRead($sidecar['extension'])) {
            return null;
        }
        $cues = $this->cueListLoader->fromPath($sidecar['path'])->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);

        return $cues->isFailure() ? null : $cues->getValue()->count();
    }

    /**
     * Names the sidecars the run embeds and any container conversion.
     *
     * @param list<Sidecar> $sidecars
     */
    private function sidecarReport(array $sidecars, bool $convertToMkv, bool $dryRun): FileReport
    {
        $items = [];
        foreach ($sidecars as $sidecar) {
            $title = $this->optionEnabled('track_titles', self::DEFAULT_TRACK_TITLES)
                ? $this->trackTitle($sidecar['language'], $sidecar['forced'], $sidecar['hearing']) : '';
            $name = $title !== '' ? $title : ($sidecar['language'] !== '' ? $sidecar['language'] : 'Undetermined');
            $items[] = ['text' => $name . ', ' . strtoupper($sidecar['extension']), 'title' => basename($sidecar['path'])];
        }
        $verb = $dryRun ? 'Would embed' : 'Embedded';
        $report = FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($sidecars), 'subtitle', 'subtitles')
            . ($convertToMkv ? ($dryRun ? ' and convert to MKV' : ' and converted to MKV') : ''))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Added));
        foreach ($sidecars as $sidecar) {
            if (isset($sidecar['languageResolution'])) {
                $report = $report->withDetail(FileReportDetail::text(basename($sidecar['path']) . ': ' . $sidecar['languageResolution'] . '.'));
            }
        }

        return $report;
    }

    /**
     * Resolves an unnamed sidecar before filtering and track creation.
     * @return array{string, string} The language and its report detail, blank for the default behavior.
     */
    private function unnamedLanguage(string $path, string $extension): array
    {
        $mode = $this->taskRunOptions->get('unnamed_subtitles', self::DEFAULT_UNNAMED_SUBTITLES);
        if ($mode === 'set') {
            $languages = self::listValues($this->taskRunOptions->get('unnamed_subtitle_language', self::DEFAULT_UNNAMED_SUBTITLE_LANGUAGE));
            $language = count($languages) === 1 ? $languages[0] : '';

            return [$language, ($this->languageUtils->displayName($language) ?: 'Undetermined') . ', set by Language to Set'];
        }
        if ($mode !== 'detect') {
            return ['', ''];
        }
        if (!CueListLoader::canRead($extension)) {
            return $this->undeterminedLanguage($path, 'this format has no readable text', null);
        }

        $cues = $this->cueListLoader->fromPath($path)->withLogLevel(LogLevel::Verbose)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return $this->undeterminedLanguage($path, 'the subtitle text could not be read', null);
        }
        $text = implode("\n", array_map(static fn(Cue $cue): string => $cue->text, $cues->getValue()->cues));
        $detection = $this->languageDetector->detect($text);
        if (!$detection->isReliable()) {
            return $this->undeterminedLanguage($path, $detection->evidence->reason(), $detection->confidence);
        }
        $iso2 = $this->languageUtils->normalizeToIso2($detection->language);
        if ($iso2 === null) {
            return $this->undeterminedLanguage($path, 'the detected language has no known code', $detection->confidence);
        }
        $language = strtolower($iso2);
        $detail = $this->languageUtils->displayName($language) . ', detected from the text'
            . self::confidence($detection->confidence);
        $this->logger->verbose(LogText::name(basename($path)) . ': ' . $detail . '.', LogCategory::forClass(self::class));

        return [$language, $detail];
    }

    /**
     * Leaves an unnamed sidecar undetermined and says why. A format with no text to read has no
     * confidence to report.
     * @return array{string, string}
     */
    private function undeterminedLanguage(string $path, string $reason, ?float $confidence): array
    {
        $detail = 'Undetermined, ' . $reason . ($confidence === null ? '' : self::confidence($confidence));
        $this->logger->verbose(LogText::name(basename($path)) . ': ' . $detail . '.', LogCategory::forClass(self::class));

        return ['', $detail];
    }

    /** A detection's confidence as Check Actual Subtitle Language shows it, such as ` (confidence 92%)`. */
    private static function confidence(float $confidence): string
    {
        return ' (confidence ' . (int) round($confidence * 100) . '%)';
    }

    /** @return list<string> */
    private static function listValues(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', Cast::toString($raw));

        return array_values(array_filter(
            array_map(static fn(mixed $item): string => strtolower(trim(Cast::toString($item))), $items),
            static fn(string $item): bool => $item !== '',
        ));
    }

    /**
     * Return the path to embed for a sidecar.
     *
     * A bitmap format such as .sup is embedded untouched. A text format is read and
     * transcoded to UTF-8, with the BOM stripped and the line endings normalized by
     * {@see SubtitleFileReader}, and a UTF-8 temp copy is written when the encoding changed
     * or a cleaning pass was requested. With `$cleanText` on, that temp is then cleaned in
     * place by {@see SubtitleCleaner}, which removes advertisements and matched patterns
     * and fixes the formatting. It is best-effort: any read or write failure falls back to
     * the original.
     */
    private function prepareSidecar(string $sidecarPath, string $extension, bool $cleanText): string
    {
        if (!in_array($extension, SubtitleFormat::textFileExtensions(), true)) {
            return $sidecarPath;
        }

        $subtitleFile = $this->taskRunFileFactory->createSubtitleFile($sidecarPath);
        $readResult = $this->subtitleFileReader->readFile($subtitleFile)->log($this->resultHandler, __METHOD__);
        if ($readResult->isFailure()) {
            return $sidecarPath; // unreadable → embed as-is
        }

        // A temp is needed only when the encoding changed or the text is to be cleaned.
        if (!$subtitleFile->isModified() && !$cleanText) {
            return $sidecarPath;
        }

        $tempPath = $this->tempPathProvider->getProcessTempDir() . DIRECTORY_SEPARATOR . basename($sidecarPath);
        if (@file_put_contents(WindowsLongPath::forPhp($tempPath), $subtitleFile->getContents()) === false) {
            $this->logger->warning('Could not write UTF-8 temp for sidecar: ' . LogText::path($sidecarPath), LogCategory::forClass(self::class));
            return $sidecarPath;
        }

        if ($cleanText) {
            // The temp is already UTF-8. The cleaner reads it, applies its passes and
            // writes the cleaned result back to the temp. A no-op leaves it as it stands.
            $this->subtitleCleaner->cleanSubtitle(
                $this->taskRunFileFactory->createSubtitleFile($tempPath),
                SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions),
            )->log($this->resultHandler, __METHOD__);
        }

        $this->logger->debug('Prepared sidecar (utf8' . ($cleanText ? '+clean' : '') . '): ' . LogText::name(basename($sidecarPath)), LogCategory::forClass(self::class));
        return $tempPath;
    }

    /**
     * The extensions to scan for. A blank list stands for every embeddable format, an
     * `@group` expands to its extensions, and a requested extension mkvmerge cannot read is
     * dropped.
     *
     * @return list<string>
     */
    private function resolveExts(): array
    {
        $listed = $this->listOption('subtitle_extensions', self::DEFAULT_SUBTITLE_EXTENSIONS);
        if ($listed === []) {
            return self::embeddableExtensions();
        }
        $unknown = [];
        $requested = ExtensionListParser::parse(implode(',', $listed), $this->extensionGroupService->getMergedGroups(), $unknown);
        foreach ($unknown as $group) {
            $this->logger->warning('Unknown extension group "@' . $group . '" in Subtitle Formats to Embed.', LogCategory::forClass(self::class));
        }
        $unsupported = array_diff($requested, self::embeddableExtensions());
        if ($unsupported !== []) {
            $this->logger->debug('Ignored subtitle formats mkvmerge cannot embed: ' . implode(', ', $unsupported), LogCategory::forClass(self::class));
        }

        return array_values(array_intersect($requested, self::embeddableExtensions()));
    }

    /**
     * A `tag-input` value, lowercased. A comma-separated string is accepted too, because an
     * API call or a webhook query may send one.
     *
     * @param list<string> $default
     * @return list<string>
     */
    private function listOption(string $key, array $default): array
    {
        return self::listValues($this->taskRunOptions->get($key, $default));
    }

    /** Read a task checkbox after option precedence has resolved its value. */
    private function optionEnabled(string $key, bool $default): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }

    /**
     * Whether a sidecar's resolved language is one of the requested languages, as
     * {@see LanguageMatcher} reads them. A blank request accepts every sidecar, and a
     * sidecar whose name carries no language reads as `und`.
     *
     * @param list<string> $languages
     */
    private function matchesLanguage(string $language, array $languages): bool
    {
        return $languages === [] || $this->languageMatcher->matches($language, $languages);
    }

    /**
     * The track title for a sidecar: its language name, followed by Forced or SDH in
     * parentheses. A sidecar with no language, or with a code that has no known name,
     * gets no title.
     */
    private function trackTitle(string $language, bool $forced, bool $hearing): string
    {
        $name = $this->languageUtils->displayName($language);
        if ($name === '' || strcasecmp($name, $language) === 0) {
            return '';
        }
        $properties = [];
        if ($forced) {
            $properties[] = SettingsRegistry::TRACK_TITLE_PROPERTY_WORDS['forced'];
        }
        if ($hearing) {
            $properties[] = SettingsRegistry::TRACK_TITLE_PROPERTY_WORDS['hearing_impaired'];
        }

        if ($properties === []) {
            return $name;
        }
        // A regional name already ends in its region, as in "Portuguese (Brazil)", and the
        // type joins that pair rather than opening a second one.
        return str_ends_with($name, ')')
            ? substr($name, 0, -1) . ', ' . implode(' ', $properties) . ')'
            : $name . ' (' . implode(' ', $properties) . ')';
    }

    /**
     * The `.sub` holding a VobSub index's images, or null when it is missing. mkvmerge
     * reads it through the `.idx`, so it is consumed along with it.
     */
    private function vobSubCompanion(string $idxPath): ?string
    {
        $base = substr($idxPath, 0, -3);
        foreach (['sub', 'SUB', 'Sub'] as $extension) {
            if (is_file(WindowsLongPath::forPhp($base . $extension))) {
                return $base . $extension;
            }
        }

        return null;
    }

    /**
     * Find a consumed sidecar after FileInstaller renames files beside the new version. The
     * new name is the one {@see SidecarFiles} gives a sidecar of the original video.
     */
    private function consumedPathAfterInstall(string $sidecar, string $originalVideo, string $installedVideo): string
    {
        if (is_file(WindowsLongPath::forPhp($sidecar))) {
            return $sidecar;
        }
        $name = basename($sidecar);
        if (SidecarFiles::sidecarNames(basename($originalVideo), [$name]) === []) {
            return $sidecar;
        }

        return PathNormalizer::join(dirname($sidecar), SidecarFiles::targetName($name, basename($originalVideo), basename($installedVideo)));
    }

    /** Moves a consumed sidecar to the trash and returns where it went, or null when it stayed. */
    private function trashSidecar(string $path): ?string
    {
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return null;
        }
        $trashFileResult = $this->trashPathProvider->getTrashFile($path, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($trashFileResult->isFailure()) {
            // The cleanup is best-effort. With the trash unavailable the consumed sidecar
            // stays in place next to the video, and the line carries the reason.
            $this->logger->warning('The trash is unavailable, so the consumed sidecar stays in place: ' . LogText::path($path)
                . '. ' . $trashFileResult->getMessage(), LogCategory::forClass(self::class));
            return null;
        }
        $trashFile = $trashFileResult->getValue();
        $trashDir = dirname($trashFile);
        $folder = $this->fileTransfer->createDirectory($trashDir)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            $this->logger->warning('Could not create trash dir for consumed sidecar: ' . LogText::path($trashDir), LogCategory::forClass(self::class));
            return null;
        }
        $trashed = $this->fileTransfer->move($path, $trashFile, TransferOptions::labeled('trash-consumed-sidecar'))
            ->log($this->resultHandler, __METHOD__);
        if ($trashed->isFailure()) {
            $this->logger->warning(
                'Could not trash consumed sidecar: ' . LogText::path($path) . ' - ' . $trashed->getMessage(),
                LogCategory::forClass(self::class),
            );
            return null;
        }
        return $trashFile;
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
