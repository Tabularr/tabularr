<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Files\TransferOptions;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Files\TrashCopyTrack;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagCheck;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\SkipsStaleMediaInfo;

/**
 * Finds subtitles whose text reads as a different language than their tag says.
 *
 * A video's embedded text tracks and the subtitle files beside it are both checked, and a
 * subtitle file selected on its own is checked as well. Each subtitle is read once per run,
 * whichever item reaches it first. `LanguageTagChecker` decides, so only a reliable reading
 * flags a subtitle, and a tag the detector cannot read is reported as unchecked.
 *
 * An MKV's tracks are read with mkvmerge and extracted with mkvextract. Any other video's tracks
 * are read through {@see ContainerSubtitleTracks} and extracted with FFmpeg, as every other
 * embedded subtitle task reads them, because mkvmerge gives an MP4's timed text track no format
 * and numbers a track by its own ID, where FFmpeg extracts by the track's place among the
 * subtitle streams. A track is named by its stream's index in both, which is mkvmerge's track ID.
 */
#[Task(
    resultProfile: TaskResultProfile::Finder,
    resultWords  : ['match' => 'Mislabeled', 'not_match' => 'Matches tag'],
    key          : '1a61c5be',
    label        : 'Check Actual Subtitle Language',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists subtitles whose text reads as a different language from their tag.',
    icon         : 'fa-language',
    category     : 'check',
    defaults     : [
        'check_file_use'   => false,
        'skip_processed'   => false,
        'write_log_file'          => true,
        'include_extensions'     => self::DEFAULT_INCLUDE_EXTS,
        'subtitle_source'  => self::DEFAULT_SUBTITLE_SOURCE,
        'languages'        => self::DEFAULT_LANGUAGES,
        'subtitle_formats' => self::DEFAULT_SUBTITLE_FORMATS,
        'backup_to_trash'  => self::DEFAULT_BACKUP_TO_TRASH,
        'preview_lines'    => self::DEFAULT_PREVIEW_LINES,
    ],
    optionsSchema: [
        [
            'key'         => 'subtitle_source',
            'type'        => 'select',
            'label'       => 'Subtitle Sources',
            'description' => 'Embedded checks the text tracks inside a video, External checks the subtitle files beside it, and ' . NameMark::OPEN . 'Embedded and External' . NameMark::CLOSE . ' checks both.',
            'options'     => [
                ['value' => self::SOURCE_BOTH, 'label' => 'Embedded and External'],
                ['value' => self::SOURCE_EMBEDDED, 'label' => 'Embedded'],
                ['value' => self::SOURCE_EXTERNAL, 'label' => 'External'],
            ],
        ],
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Tagged Languages to Check',
            'description' => 'Only subtitles in these languages are checked, and und covers undetermined languages, including missing language tags. Leave blank to check every subtitle.',
        ],
        [
            'key'         => 'subtitle_formats',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleFormat,
            'label'       => 'Subtitle Formats to Check',
            'description' => 'Subtitles in other formats are skipped. An image format such as sup has no text to read.',
        ],
        [
            'key'         => 'backup_to_trash',
            'type'        => 'checkbox',
            'label'       => 'Copy Flagged to Trash',
            'description' => 'Each flagged embedded track is also copied to the trash as a subtitle file of its own, so you can read it. No file in a library changes, and a dry run copies none.',
            'folded'      => true,
        ],
        [
            'key'         => 'preview_lines',
            'type'        => 'number',
            'label'       => 'Logged Cues Per Subtitle',
            'description' => 'The first cues of each flagged subtitle, up to this many, are written to the run log. 0 writes none.',
            'min'         => 0,
            'unit'        => 'cues',
            'folded'      => true,
        ],
    ],
    resultColumns: [
        ['key' => 'mislabeled_subtitles', 'label' => 'Reads As', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'text.language'],
        ['column' => 'text.format'],
        ['result' => 'mislabeled_subtitles'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A video' => [ExternalTool::MkvMerge],
        'A video in an MKV, MKA, MKS, or WebM' => [ExternalTool::MkvExtract],
        'A WebVTT track in one of those' => [ExternalTool::Ffmpeg],
        'A video in any other container' => [ExternalTool::Ffmpeg],
    ],
    searchTerms: ['detect language', 'wrong language', 'mislabeled'],
)]
class CheckSubtitleLanguages extends AbstractBatchProcessor
{
    use SkipsStaleMediaInfo;

    public const string SOURCE_BOTH = 'both';
    public const string SOURCE_EMBEDDED = 'embedded';
    public const string SOURCE_EXTERNAL = 'external';
    public const string DEFAULT_SUBTITLE_SOURCE = self::SOURCE_BOTH;

    /** @var list<string> Videos carry the embedded tracks, and subtitle files are checked directly. */
    public const array DEFAULT_INCLUDE_EXTS = ['@video', '@subtitle'];

    /** @var list<string> `und` is the tag of a subtitle that names no language. */
    public const array DEFAULT_LANGUAGES = ['en', LanguageTagChecker::UNDETERMINED_TAG];

    /** @var list<string> */
    public const array DEFAULT_SUBTITLE_FORMATS = ['srt', 'ass', 'ssa', 'vtt'];

    /** Copying is more than a check, so a run copies only when a person turns it on. */
    public const bool DEFAULT_BACKUP_TO_TRASH = false;
    public const int DEFAULT_PREVIEW_LINES = 5;

    #[SkipReason(when: 'A subtitle file is selected on its own and *Subtitle Sources* is Embedded.')]
    private const string EMBEDDED_ONLY = 'This run checks embedded subtitles only';

    #[SkipReason(when: 'The run reads one subtitle of the file that has visible text, and its text is in the language of its tag. A blank subtitle beside it is named in a line below the result.')]
    private const string ONE_MATCHES = "The subtitle's text matches its {language} tag";

    #[SkipReason(when: 'The run reads more than one subtitle of the file that has visible text, and the text of each is in the language of its tag. The lines below the result name each subtitle, a blank one included.')]
    private const string EVERY_ONE_MATCHES = "Every subtitle's text matches its language tag";

    #[SkipReason(when: 'The text of each subtitle the check could judge is in the language of its tag, and the lines below the result name the subtitles it could not judge and why. Nobody knows whether those match their tags. A blank subtitle is not one the check could not judge, and is named in a line of its own.', blocked: true)]
    private const string EVERY_JUDGED_MATCHES = 'The text matches its language tag in every subtitle the check could judge';

    #[SkipReason(when: 'Every subtitle of the file that has visible text is too short or too mixed to tell its language. The lines below the result name each subtitle, a blank one included.', blocked: true)]
    private const string LANGUAGE_NOT_TOLD = 'The language of the text could not be told';

    #[SkipReason(when: 'Every subtitle of the file that has visible text is tagged with a language the check cannot read. The lines below the result name each subtitle and its tag, a blank one included.', blocked: true)]
    private const string TAG_NOT_READ = 'The tag names a language the check cannot read';

    #[SkipReason(when: 'The check could judge no subtitle of the file that has visible text, and for different reasons: the text of at least one is too short or too mixed to tell its language, and at least one is tagged with a language the check cannot read. The lines below the result say which, and name a blank subtitle beside them. Where every one gives the same reason, that reason is the result instead.', blocked: true)]
    private const string NONE_JUDGED = '{count} subtitles could not be judged, for {reasons} different reasons';

    #[SkipReason(when: 'The run reads one subtitle of the file, and it is blank: it has no cues, or every cue holds only spaces, zero-width spaces, or markup, such as the blank track *Add Blank Forced Subtitle Tracks* adds. Nothing in it can disagree with its tag.')]
    private const string ONE_BLANK = 'The subtitle is blank, so it has no language to check';

    #[SkipReason(when: 'The run reads more than one subtitle of the file, and each is blank: it has no cues, or every cue holds only spaces, zero-width spaces, or markup. The lines below the result name each subtitle.')]
    private const string EVERY_BLANK = 'Every subtitle is blank, so none has a language to check';

    #[SkipReason(when: 'The run already flagged a subtitle of the file, under its video or on its own, so the subtitle is listed once.')]
    private const string LISTED_ELSEWHERE = "A subtitle's text does not match its language tag, as listed under {file}";

    #[SkipReason(when: 'The run finds no subtitle in the video or beside it, in the places *Subtitle Sources* names.')]
    private const string NOTHING_FOUND = 'No subtitle found';

    #[SkipReason(when: 'The run finds one subtitle, and its language is not in *Tagged Languages to Check* or its format is not in *Subtitle Formats to Check*.')]
    private const string ONE_LEFT_OUT = 'The check leaves out the subtitle, because its language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*';

    #[SkipReason(when: 'The run finds more than one subtitle, and the language or the format of each is outside *Tagged Languages to Check* or *Subtitle Formats to Check*.')]
    private const string EVERY_LEFT_OUT = "The check leaves out every subtitle, because each one's language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*";

    /** Containers mkvextract reads. Every other container goes through ffmpeg. */
    private const array MATROSKA_EXTENSIONS = ['mkv', 'mka', 'mks', 'webm'];

    /**
     * Subtitle files already seen in this run, by path with forward slashes: whether each was
     * read or left out by its language or format, the file it was flagged under, and why it
     * could not be read.
     *
     * @var array<string, array{read: bool, leftOut: bool, flaggedUnder: ?string, failure: ?Result<never>, verdict: ?array{subject: string, line: string, verdict: LanguageTagVerdict, tag: string}}>
     */
    private array $checkedSubtitles = [];

    /**
     * What the check found for each subtitle of the file in hand that it read: the subtitle,
     * named by its track or file, the sentence that answers whether its text matches its tag,
     * the verdict behind that sentence, and the tag.
     *
     * @var list<array{subject: string, line: string, verdict: LanguageTagVerdict, tag: string}>
     */
    private array $verdicts = [];

    /** The subtitles read for the file in hand, which tells a clean file from one with nothing to check. */
    private int $subtitlesRead = 0;

    /** The subtitles of the file in hand whose language or format the options leave out. */
    private int $subtitlesLeftOut = 0;

    /** @var list<Result<never>> Why each subtitle of the file in hand could not be read. */
    private array $readFailures = [];

    /** Whether the folder of the file in hand could not be listed, so its subtitle files are unread. */
    private bool $folderUnlisted = false;

    /** The file an earlier item of the run flagged a subtitle of the file in hand under. */
    private ?string $listedUnder = null;

    public function __construct(
        Config                                          $config,
        LoggerInterface                                 $logger,
        ResultHandler                                   $resultHandler,
        private readonly SubtitleTrackProvider          $subtitleTrackProvider,
        private readonly MkvMergeProvider               $mkvMergeProvider,
        private readonly SubtitleHelper                 $subtitleHelper,
        private readonly SubtitleExtractorUsingMkvMerge $mkvMergeExtractor,
        private readonly SubtitleExtractorUsingFfmpeg   $ffmpegExtractor,
        private readonly CueListLoader                  $cueListLoader,
        private readonly LanguageTagChecker             $languageTagChecker,
        private readonly SidecarSubtitleScanner         $sidecarScanner,
        private readonly SubtitleNameParser             $nameParser,
        private readonly LanguageUtils                  $languageUtils,
        private readonly TaskRunOptions                 $taskRunOptions,
        private readonly TrashPathProvider              $trashPathProvider,
        private readonly FileTransfer                   $fileTransfer,
        private readonly LanguageMatcher                $languageMatcher,
        private readonly ContainerSubtitleTracks        $containerTracks,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        // One processor instance drains many runs, so the set starts empty for each.
        $this->checkedSubtitles = [];
    }

    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        $this->checkedSubtitles = [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $source = $this->subtitleSource();
        $this->subtitlesRead = 0;
        $this->subtitlesLeftOut = 0;
        $this->readFailures = [];
        $this->folderUnlisted = false;
        $this->listedUnder = null;
        $this->verdicts = [];

        if (self::isSubtitleFile($taskRunFile->getRealPath())) {
            if ($source === self::SOURCE_EMBEDDED) {
                return ItemResult::skipped(TaskSkip::of(self::EMBEDDED_ONLY), logLevel: LogLevel::Verbose);
            }
            $external = $this->checkExternal($taskRunFile->getRealPath(), null, $taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($external->isFailure()) {
                return $external;
            }

            return $this->outcome($taskRunFile, $external->getValue());
        }

        $flagged = [];
        if ($source !== self::SOURCE_EMBEDDED) {
            $sidecars = $this->sidecarScanner->scan($taskRunFile->getRealPath(), $this->subtitleFormats())->log($this->resultHandler, __METHOD__);
            if ($sidecars->isFailure()) {
                $this->readFailures[] = $sidecars;
                $this->folderUnlisted = true;
            }
            foreach ($sidecars->isSuccess() ? array_column($sidecars->getValue(), 'path') : [] as $sidecar) {
                $external = $this->checkExternal($sidecar, pathinfo($taskRunFile->getRealPath(), PATHINFO_FILENAME), $taskRunFile)
                    ->log($this->resultHandler, __METHOD__);
                if ($external->isSuccess()) {
                    array_push($flagged, ...$external->getValue());
                }
            }
        }

        if ($source !== self::SOURCE_EXTERNAL) {
            $embedded = $this->checkEmbedded($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($embedded->isFailure() && $flagged === []) {
                return $this->staleMediaInfoSkip($embedded, $taskRunFile->getRealPath(), LogCategory::forClass(self::class)) ?? $embedded;
            }
            if ($embedded->isSuccess()) {
                array_push($flagged, ...$embedded->getValue());
            }
        }

        return $this->outcome($taskRunFile, $flagged);
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var SubtitleTrackCollection|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }

    /**
     * A match carrying one label per flagged subtitle, or a no-op when nothing was flagged.
     *
     * @param list<string> $flagged
     * @return Result<ProcessOutcome>
     */
    private function outcome(TaskRunFile $taskRunFile, array $flagged): Result
    {
        if ($flagged === [] && $this->listedUnder !== null) {
            return ItemResult::skipped(TaskSkip::of(self::LISTED_ELSEWHERE, file: $this->listedUnder), logLevel: LogLevel::Verbose);
        }
        if ($this->subtitlesRead === 0 && $this->readFailures !== []) {
            return $this->readFailures[0];
        }
        if ($this->subtitlesRead === 0) {
            if ($this->subtitlesLeftOut > 1) {
                $skip = TaskSkip::of(self::EVERY_LEFT_OUT);
            } elseif ($this->subtitlesLeftOut === 1) {
                $skip = TaskSkip::of(self::ONE_LEFT_OUT);
            } else {
                $skip = TaskSkip::of(self::NOTHING_FOUND);
            }

            return ItemResult::skipped($skip, 'No subtitle to check.', LogLevel::Verbose);
        }
        if ($flagged === [] && $this->judgedVerdicts() === []) {
            return ItemResult::skipped($this->withUnread($this->unflagged()), 'No subtitle with visible text to check.', LogLevel::Verbose);
        }
        if ($flagged === []) {
            $this->logger->verbose('No mislabeled subtitles found.', LogCategory::forClass(self::class));

            return ItemResult::unchanged($this->withUnread($this->unflagged()), 'No mislabeled subtitles found.');
        }

        $summary = implode('; ', $flagged);
        $this->recordFileResult($taskRunFile, null, ['mislabeled_subtitles' => $summary]);
        $report = FileReport::summary($summary);
        foreach ($this->verdicts as $verdict) {
            if ($verdict['verdict'] === LanguageTagVerdict::Blank) {
                $report = $report->withDetail(FileReportDetail::text(self::verdictText($verdict)));
            }
        }

        return Result::successWithObject(
            ProcessOutcome::matched()->withReport($report),
            'Mislabeled subtitles found.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The answer for a file none of whose subtitles is flagged: whether the text of each matches
     * its language tag, and, when there is more than one subtitle or one the check could not
     * judge, a line for each subtitle that says what the check found. A blank subtitle has nothing
     * that can disagree with its tag, so the answer is the one the other subtitles give, as if the
     * blank ones were not there, and each blank one is named in a line of its own. A file whose
     * every subtitle is blank says so.
     */
    private function unflagged(): TaskSkip
    {
        $judged = $this->judgedVerdicts();
        if ($judged === []) {
            if (count($this->verdicts) === 1) {
                return TaskSkip::of(self::ONE_BLANK);
            }
            $skip = TaskSkip::of(self::EVERY_BLANK);
            foreach ($this->verdicts as $verdict) {
                $skip = $skip->withDetail(FileReportDetail::text(self::verdictText($verdict)));
            }

            return $skip;
        }
        $matched = array_values(array_filter($judged, static fn(array $verdict): bool => $verdict['verdict'] === LanguageTagVerdict::Matches));
        $skip = match (true) {
            $matched === [] => self::noneJudged($judged),
            count($judged) === 1 => TaskSkip::of(self::ONE_MATCHES, language: $this->tagName($matched[0]['tag'] ?? '')),
            count($matched) === count($judged) => TaskSkip::of(self::EVERY_ONE_MATCHES),
            default => TaskSkip::of(self::EVERY_JUDGED_MATCHES),
        };
        // One subtitle that matches needs no line, because the answer names it, and the reason of a
        // file the check could judge nothing in holds its lines, but a blank subtitle beside either
        // still gets its own.
        $onlyBlankLines = count($judged) === 1 || $matched === [];
        foreach ($this->verdicts as $verdict) {
            if (!$onlyBlankLines || $verdict['verdict'] === LanguageTagVerdict::Blank) {
                $skip = $skip->withDetail(FileReportDetail::text(self::verdictText($verdict)));
            }
        }

        return $skip;
    }

    /**
     * The reason of a file none of whose subtitles the check could judge: the cause every one of
     * them gives, or how many there are and for how many causes, with the line of each below it.
     *
     * @param list<array{subject: string, line: string, verdict: LanguageTagVerdict, tag: string}> $judged
     */
    private static function noneJudged(array $judged): TaskSkip
    {
        return TaskSkip::fromNotes(self::NONE_JUDGED, array_map(static function (array $verdict): SkipNote {
            $line = FileReportDetail::text(self::verdictText($verdict));

            $cause = $verdict['verdict'] === LanguageTagVerdict::Unchecked ? TaskSkip::of(self::TAG_NOT_READ) : TaskSkip::of(self::LANGUAGE_NOT_TOLD);

            return new SkipNote($cause->withDetail($line), $line);
        }, $judged));
    }

    /**
     * The verdicts of the file in hand on subtitles that have visible text.
     *
     * @return list<array{subject: string, line: string, verdict: LanguageTagVerdict, tag: string}>
     */
    private function judgedVerdicts(): array
    {
        return array_values(array_filter($this->verdicts, static fn(array $verdict): bool => $verdict['verdict'] !== LanguageTagVerdict::Blank));
    }

    /**
     * A verdict's line below the result, led by the track or the file name it is about.
     *
     * @param array{subject: string, line: string, verdict: LanguageTagVerdict, tag: string} $verdict
     */
    private static function verdictText(array $verdict): string
    {
        return $verdict['subject'] === '' ? $verdict['line'] : $verdict['subject'] . ': ' . $verdict['line'];
    }

    /**
     * Adds how many subtitles the options left out and which could not be read, so a clean
     * file's "every subtitle" is not read as all of the file's subtitles.
     */
    private function withUnread(TaskSkip $skip): TaskSkip
    {
        if ($this->subtitlesLeftOut > 0) {
            $skip = $skip->withDetail(FileReportDetail::text('The check left out ' . CountFormatter::withNoun($this->subtitlesLeftOut, 'subtitle', 'subtitles')
                . ', because ' . ($this->subtitlesLeftOut === 1 ? 'its' : 'their') . NameMark::fromStars(' language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*')));
        }
        $unread = count($this->readFailures);
        if ($this->folderUnlisted) {
            --$unread;
            $skip = $skip->withDetail(FileReportDetail::text('The folder could not be listed, so no subtitle file was checked'));
        }

        return $unread === 0
            ? $skip
            : $skip->withDetail(FileReportDetail::text('Could not read ' . CountFormatter::withNoun($unread, 'subtitle', 'subtitles')));
    }

    /** Counts a subtitle file the options leave out, and keeps that for a later item of the run that meets it again. */
    private function leaveOut(string $key): void
    {
        $this->subtitlesLeftOut++;
        $this->checkedSubtitles[$key]['leftOut'] = true;
    }

    /**
     * Checks one subtitle file, unless this run already has.
     *
     * @param ?string $videoStem The stem of the video the file sits beside, which lets its tags be read in any order.
     * @return Result<list<string>> The label of the file when it is flagged.
     */
    private function checkExternal(string $path, ?string $videoStem, TaskRunFile $item): Result
    {
        $key = PathNormalizer::toUnix($path);
        if (isset($this->checkedSubtitles[$key])) {
            $this->logger->debug('Already checked in this run: ' . LogText::path($path), LogCategory::forClass(self::class));
            $seen = $this->checkedSubtitles[$key];
            $this->subtitlesRead += $seen['read'] ? 1 : 0;
            $this->subtitlesLeftOut += $seen['leftOut'] ? 1 : 0;
            $this->listedUnder ??= $seen['flaggedUnder'];
            if ($seen['verdict'] !== null && $seen['flaggedUnder'] === null) {
                $this->verdicts[] = $seen['verdict'];
            }
            if ($seen['failure'] !== null) {
                $this->readFailures[] = $seen['failure'];
            }

            return Result::successWithArray([]);
        }
        $this->checkedSubtitles[$key] = ['read' => false, 'leftOut' => false, 'flaggedUnder' => null, 'failure' => null, 'verdict' => null];

        $name = basename($path);
        if (!in_array(strtolower(FileExtension::of($path)), $this->subtitleFormats(), true)) {
            $this->leaveOut($key);

            return Result::successWithArray([], 'Skipped ' . LogText::name($name) . '. Its format is not checked.', LogLevel::Verbose);
        }
        $tag = $this->nameParser->parse($name, $videoStem)->language;
        if (!$this->isLanguageSelected($tag)) {
            $this->leaveOut($key);

            return Result::successWithArray([], 'Skipped ' . LogText::name($name) . '. Its language is not checked.', LogLevel::Verbose);
        }

        $cues = $this->cueListLoader->fromPath($path)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            $failure = Result::parsingFailure("Could not read the subtitle file\n" . LogText::name($name))->withCause($cues);
            $this->checkedSubtitles[$key]['failure'] = $failure;
            $this->readFailures[] = $failure;

            return $failure;
        }
        $this->checkedSubtitles[$key]['read'] = true;
        $this->subtitlesRead++;
        $cueList = $cues->getValue();
        // A subtitle file the run was given on its own is the row's own file, so its answer
        // needs no name, and a subtitle file beside a video is named by its file name.
        $label = $this->judge($this->languageTagChecker->checkCues($cueList, $tag), $videoStem === null ? '' : $name, $name, $cueList);
        $last = array_key_last($this->verdicts);
        $this->checkedSubtitles[$key]['verdict'] = $last === null ? null : $this->verdicts[$last];
        if ($label !== null) {
            $this->checkedSubtitles[$key]['flaggedUnder'] = basename($item->getRealPath());
        }

        return Result::successWithArray($label === null ? [] : [$label]);
    }

    /**
     * Checks the selected text tracks inside a video.
     *
     * @return Result<list<string>> The label of each flagged track.
     */
    private function checkEmbedded(TaskRunFile $taskRunFile): Result
    {
        $matroska = in_array(strtolower($taskRunFile->getExtension()), self::MATROSKA_EXTENSIONS, true);
        $tracksResult = $matroska ? $this->matroskaTracks($taskRunFile) : $this->containerTracks->read($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($tracksResult->getFailureReason() === ContainerTrackFailure::StaleMediaInfo) {
            return Result::invalidMetadataFailure('The stored media information is older than the file', LogLevel::Info)
                ->withFailureReason(ContainerTrackFailure::StaleMediaInfo)
                ->withCause($tracksResult);
        }
        if ($tracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        /** @var SubtitleTrackCollection $tracks */
        $tracks = $tracksResult->getValue();

        $formats = $this->subtitleFormats();
        $selected = $tracks->filter(fn(SubtitleTrack $track): bool => in_array(strtolower($track->getExtension()), $formats, true)
            && $this->isLanguageSelected($track->getLanguageTag()));
        $this->subtitlesLeftOut += count($tracks) - count($selected);
        if ($selected->isEmpty()) {
            return Result::successWithArray([], 'No embedded subtitle tracks to check.', LogLevel::Verbose);
        }

        // Only the selected tracks are extracted, so cleanup removes exactly what was written.
        $taskRunFile->setItemDataValue('tracks', $selected);
        $extractor = $matroska ? $this->mkvMergeExtractor : $this->ffmpegExtractor;
        $extracted = $extractor->extractSubtitles($taskRunFile, $selected)->log($this->resultHandler, __METHOD__);
        if ($extracted->isFailure()) {
            return Result::dependencyFailure('Could not extract the subtitles')->withCause($extracted);
        }

        $flagged = [];
        foreach ($selected as $track) {
            $cues = $this->cueListLoader->fromPath($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($cues->isFailure()) {
                $this->readFailures[] = Result::parsingFailure("Could not read the subtitle track\nTrack " . ($matroska ? $track->getId() : ($track->getStreamOrder() ?? $track->getId())))->withCause($cues);
                continue;
            }
            $this->subtitlesRead++;
            $cueList = $cues->getValue();
            $tag = $track->getLanguage();
            $name = 'Track ' . ($matroska ? $track->getId() : ($track->getStreamOrder() ?? $track->getId()));
            $logSubject = $name . ' ' . (LanguageTagChecker::isUntagged($tag) ? 'undetermined' : $tag);
            $label = $this->judge($this->languageTagChecker->checkCues($cueList, $tag), $name, $logSubject, $cueList);
            if ($label !== null) {
                $this->backUp($taskRunFile, $track);
                $flagged[] = $label;
            }
        }

        return Result::successWithArray($flagged);
    }

    /**
     * The subtitle tracks of an MKV, as mkvmerge reads them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function matroskaTracks(TaskRunFile $taskRunFile): Result
    {
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();
        return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Logs a verdict, keeps the sentence that answers it for the file's result, previews a
     * flagged subtitle, and returns its label when it is flagged.
     *
     * @param string $subject The track, or the file name of a subtitle beside a video, that the label leads with, or nothing for the row's own subtitle file.
     * @param string $logSubject The track with its tag, or the file name, that the log leads with.
     */
    private function judge(LanguageTagCheck $check, string $subject, string $logSubject, CueList $cues): ?string
    {
        $line = $this->verdictLine($check);
        $this->verdicts[] = ['subject' => $subject, 'line' => $line, 'verdict' => $check->verdict, 'tag' => $check->tag];

        return $this->logVerdict($check, $logSubject, $cues) ? ($subject === '' ? $line : $subject . ': ' . $line) : null;
    }

    /**
     * The sentence that answers whether a subtitle's text matches its language tag, in the
     * task's own terms, such as "The text matches its English tag" or "Tagged English, but the
     * text reads as Japanese".
     */
    private function verdictLine(LanguageTagCheck $check): string
    {
        $readsAs = $this->languageName($check->detection?->language);
        $untagged = LanguageTagChecker::isUntagged($check->tag);
        $tagged = $untagged ? 'Has no language tag, and' : 'Tagged ' . $this->tagName($check->tag) . ', but';

        return match ($check->verdict) {
            LanguageTagVerdict::Matches => 'The text matches its ' . $this->tagName($check->tag) . ' tag',
            LanguageTagVerdict::Mislabeled, LanguageTagVerdict::Untagged => $tagged . ' the text reads as ' . $readsAs,
            LanguageTagVerdict::Undetermined => $tagged . ' the language of the text could not be told',
            LanguageTagVerdict::Unchecked => 'Tagged ' . $this->tagName($check->tag) . ', a language the check cannot read',
            LanguageTagVerdict::Blank => 'The track is blank, so it has no language to check',
        };
    }

    /**
     * The name of the language a tag names, such as English for eng and Middle English for enm, or
     * the tag itself when it names none Tabularr knows.
     */
    private function tagName(string $tag): string
    {
        $iso2 = $this->languageUtils->normalizeToIso2($tag);

        return ($iso2 !== null ? $this->languageUtils->getNameFromIso2($iso2) : null) ?? $this->languageUtils->unmappedLanguageName($tag) ?? $tag;
    }

    /**
     * Logs what the check found, previews a flagged subtitle, and says whether it is flagged.
     *
     * @param string $subject The track with its tag, or the file name, that the log leads with.
     */
    private function logVerdict(LanguageTagCheck $check, string $subject, CueList $cues): bool
    {
        $detection = $check->detection;
        $readsAs = $this->languageName($detection?->language);

        if ($check->verdict === LanguageTagVerdict::Unchecked) {
            $this->logger->verbose($subject . ' is tagged ' . $check->tag . ', a language the check cannot read.', LogCategory::forClass(self::class));

            return false;
        }
        if ($check->verdict === LanguageTagVerdict::Blank) {
            $this->logger->verbose($subject . ' is blank, so it has no language to check.', LogCategory::forClass(self::class));

            return false;
        }
        if ($detection === null || $check->verdict === LanguageTagVerdict::Undetermined) {
            $reason = $detection === null ? '' : ': ' . $detection->evidence->reason();
            $this->logger->verbose($subject . ' could not be judged' . $reason . '.', LogCategory::forClass(self::class));

            return false;
        }
        if ($check->verdict === LanguageTagVerdict::Matches) {
            $this->logger->verbose($subject . ' reads as ' . $readsAs . ', as tagged.', LogCategory::forClass(self::class));

            return false;
        }

        $runnerUp = $detection->runnerUp === null ? '' : ', runner-up ' . $this->languageName($detection->runnerUp);
        $this->logger->verbose(
            $subject . ' reads as ' . $readsAs . ', confidence ' . (int) round($detection->confidence * 100) . '%' . $runnerUp . '.',
            LogCategory::forClass(self::class),
        );
        $this->showPreviewLines($cues);

        return true;
    }

    /** Copies a flagged embedded track to the trash, so it can be read after the run. */
    private function backUp(TaskRunFile $taskRunFile, SubtitleTrack $track): void
    {
        if ($this->runOptions->isDryRun()
            || !Cast::toBool($this->taskRunOptions->get('backup_to_trash', self::DEFAULT_BACKUP_TO_TRASH), self::DEFAULT_BACKUP_TO_TRASH)) {
            return;
        }

        // The task-run file anchors the trash folder, because the extracted track is a temp copy.
        $sourcePath = $track->getSubtitleFile()->getRealPath();
        // The copy asks the trash disk for its room before a folder is made for it.
        $trashResult = $this->trashPathProvider->getTrashVariantFile($taskRunFile->getRealPath(), $sourcePath, 'ORIGINAL', TrashFolder::of(self::class), copy: OutputRoom::trashCopyOfTrack('subtitle', $taskRunFile->getRealPath()));
        if ($trashResult->isFailure()) {
            // The trash is unavailable or its disk has no room. The copy is a courtesy, so the
            // detection still stands.
            $trashResult->log($this->resultHandler, __METHOD__);

            return;
        }

        $trashFile = $trashResult->getValue();
        $copy = $this->fileTransfer
            ->copy($sourcePath, $trashFile, TransferOptions::labeled('trash-foreign-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($copy->isFailure()) {
            $this->logger->warning('Failed to create backup copy: ' . LogText::path($trashFile) . ' - ' . $copy->getMessage(), LogCategory::forClass(self::class));

            return;
        }

        // TrashRetentionSweeper expires only what a ledger names, so the copy is recorded.
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashFile), $track->getId(), trackInfo: new TrashCopyTrack($track->getLanguage(), $track->getExtension(), $track->isForced(), $track->isHearingImpaired(), $track->getTitle()));
        $this->logger->info('"' . LogText::path($trashFile) . '"', ConsoleLabel::ORIGINAL_COPY);
    }

    /** Writes the first cues of a flagged subtitle to the run log, each behind its start time. */
    private function showPreviewLines(CueList $cues): void
    {
        $limit = max(0, Cast::toInt(
            $this->taskRunOptions->get('preview_lines', self::DEFAULT_PREVIEW_LINES),
            self::DEFAULT_PREVIEW_LINES,
        ));
        foreach (array_slice($cues->cues, 0, $limit) as $cue) {
            $start = self::timestamp($cue->startMs);
            $text = str_replace("\n", "\n" . str_repeat(' ', strlen($start . ': ')), $cue->text);
            $this->logger->info($start . ': ' . $text);
        }
    }

    /**
     * Whether a tag is one the run checks, as {@see LanguageMatcher} reads the list. A blank
     * list selects every tag, and `und` selects subtitles with no tag.
     */
    private function isLanguageSelected(string $tag): bool
    {
        $languages = $this->taskRunOptions->getList('languages', self::DEFAULT_LANGUAGES);

        return $languages === [] || $this->languageMatcher->matches($tag, $languages);
    }

    /**
     * The formats checked, shared by embedded tracks and subtitle files so the two cannot disagree.
     *
     * @return list<string>
     */
    private function subtitleFormats(): array
    {
        return $this->taskRunOptions->getStringList('subtitle_formats', self::DEFAULT_SUBTITLE_FORMATS);
    }

    private function subtitleSource(): string
    {
        $source = $this->taskRunOptions->get('subtitle_source', self::DEFAULT_SUBTITLE_SOURCE);

        return in_array($source, [self::SOURCE_BOTH, self::SOURCE_EMBEDDED, self::SOURCE_EXTERNAL], true)
            ? $source
            : self::DEFAULT_SUBTITLE_SOURCE;
    }

    private function languageName(?string $iso2): string
    {
        if ($iso2 === null) {
            return 'an unknown language';
        }

        return $this->languageUtils->getNameFromIso2($iso2) ?? $iso2;
    }

    /** Whether a path is a subtitle file rather than a video, by the built-in subtitle extensions. */
    private static function isSubtitleFile(string $path): bool
    {
        $extension = strtolower(FileExtension::of($path));

        return in_array($extension, ExtensionGroupDefaults::getBuiltInGroup('subtitle'), true);
    }

    /** A start time in the SRT form, `00:01:02,345`. */
    private static function timestamp(int $milliseconds): string
    {
        $seconds = intdiv($milliseconds, 1000);

        return sprintf('%02d:%02d:%02d,%03d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60, $milliseconds % 1000);
    }
}
