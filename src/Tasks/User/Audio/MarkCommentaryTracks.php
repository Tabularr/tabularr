<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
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
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLabel;
use App\Tasks\TrackEdit\TrackPropertyEdit;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;

/**
 * Sets the commentary flag on the audio tracks whose title says they are a commentary, so a
 * player never picks one as the main audio.
 *
 * A Matroska file holds the flag as FlagCommentary, which mkvpropedit writes where the file
 * stands, and an MP4 or an M4V as the commentary role FFmpeg writes as the track's `kind`. The
 * edit goes through {@see TrackEditApplier}, as an Edit Tracks edit of the flag alone does, so
 * File History puts an MKV's flags back and an MP4 is a new version of the file.
 *
 * A track the title alone cannot settle is listed and left: the Default track, the only audio
 * track, and a title that says the track has no commentary, such as "No Commentary". A person
 * marks such a track with Edit Tracks.
 */
#[Task(
    key          : '1bc47f76',
    label        : 'Mark Commentary Tracks',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    keepsNoCopy  : true,
    fileHistoryRestores: true,
    description  : 'The commentary flag is set on audio tracks whose title says they are a commentary, so a player never picks one as the main audio, in MKV, MP4, and M4V files.',
    icon         : 'fa-microphone-lines',
    category     : 'audio',
    changeVerb   : 'marked',
    defaults     : [
        'include_extensions' => VideoContainers::EDIT_TRACKS,
        'title_words'        => self::DEFAULT_TITLE_WORDS,
        'include_subtitles'  => self::DEFAULT_INCLUDE_SUBTITLES,
    ],
    optionsSchema: [
        [
            'key'         => 'title_words',
            'type'        => 'tag-input',
            'label'       => 'Words That Name a Commentary',
            'description' => 'A track whose title holds one of these words, in any letter case, is marked as a commentary.',
        ],
        [
            'key'         => 'include_subtitles',
            'type'        => 'checkbox',
            'label'       => 'Include Subtitle Tracks',
            'description' => 'Subtitle tracks whose title names a commentary are marked too, so a player does not show the commentary\'s subtitles in place of the film\'s.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It sets the commentary flag on the tracks whose titles name a commentary, so the output holds no choice a person could correct, and other words are chosen in ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . '.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor: [
        'An MKV' => [ExternalTool::MkvPropEdit],
        'An MP4 or M4V' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    // Required Extensions was mkv, mp4, and m4v before version 3, when the task took MOV. A preset or
    // schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    searchTerms: ['director\'s commentary'],
)]
class MarkCommentaryTracks extends AbstractBatchProcessor
{
    /**
     * The word for a commentary in the languages whose releases most often carry one, so a run
     * finds a German "Kommentar" or a French "Commentaire" as it finds "Commentary".
     *
     * @var list<string>
     */
    public const array DEFAULT_TITLE_WORDS = ['Commentary', 'Kommentar', 'Commentaire', 'Commento', 'Comentario', 'Comentário', 'Commentaar', 'Komentarz'];

    /** The task's name says audio tracks, so subtitle tracks are marked only when a person asks. */
    public const bool DEFAULT_INCLUDE_SUBTITLES = false;

    /** Words before a commentary word that say the track has none, as in "No Commentary". */
    private const string NEGATION = '/\b(no|without|sans|ohne|sin|senza|zonder|bez|non)\s*[-:]?\s*$/iu';

    #[SkipReason(when: 'The file is not an MKV, an MP4, or an M4V, which are the containers that hold a commentary flag Tabularr can write. A MOV holds none.', blocked: true)]
    private const string OTHER_CONTAINER = 'Commentary flags are set in MKV, MP4, and M4V files only. Convert this video to MKV first';

    #[SkipReason(when: 'The file is a MOV, and the change needs a language that QuickTime\'s own table of languages does not hold, or a *Forced*, *Hearing Impaired (SDH)*, *Visually Impaired (AD)*, or *Commentary* flag, none of which a MOV holds.', blocked: true)]
    private const string MOV_CANNOT_HOLD = 'A MOV file cannot hold {what}. Convert this video to MKV first';

    #[SkipReason(when: 'No track the run looks at has a title that holds a word of *Words That Name a Commentary*.')]
    private const string NO_COMMENTARY_TITLE = 'No track title names a commentary';

    #[SkipReason(when: 'Every track whose title names a commentary already carries the commentary flag.')]
    private const string ALREADY_MARKED = 'Every commentary track is already marked';

    #[SkipReason(when: 'Each track whose title names a commentary is one the title alone cannot settle, and the tracks give different reasons: the Default track, the only audio track, or a title that says the track has no commentary. A line for each track says which, and a person marks it with Edit Tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string ONLY_UNSURE = 'Left {count} tracks whose titles name a commentary, for {reasons} different reasons';

    #[SkipReason(when: 'The title of the *Default* track names a commentary, and a *Default* track is seldom one, so a person marks it with *Edit Tracks*.')]
    private const string DEFAULT_TRACK = "A *Default* track's title names a commentary";

    #[SkipReason(when: 'The title of the only audio track names a commentary, and a file\'s only audio track is seldom one, so a person marks it with *Edit Tracks*.')]
    private const string ONLY_AUDIO = "The only audio track's title names a commentary";

    #[SkipReason(when: 'The title of the track names a commentary and says the track has none, such as "No Commentary".')]
    private const string NEGATED = 'A title that names a commentary says the track has none';

    /** Why a track whose title names a commentary is left, as a clause after "because". */
    private const string WHY_NEGATED = 'its title says it has no commentary';

    private const string WHY_ONLY_AUDIO = 'it is the only audio track';

    /** What a person does with a track the run left, which the result says once. */
    private const string MARK_BY_HAND = '*Edit Tracks* marks a track as a commentary.';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfo,
        private readonly TrackSnapshotService $snapshots,
        private readonly MediaFileRepository $files,
        private readonly TrackEditApplier $applier,
        private readonly TrackPropertyRecorder $trackProperties,
        private readonly LanguageUtils $languageUtils,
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
     * The videos with an audio track, or a subtitle track while those are marked too, whose title
     * holds a word of the list, as {@see processItem()} reads each title. A blank list selects
     * nothing.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $tables = ['mediainfo_audio_tracks'];
        if ($this->includesSubtitles()) {
            $tables[] = 'mediainfo_text_tracks';
        }
        $words = [];
        foreach ($this->titleWords() as $word) {
            $name = $allocator->next();
            $words[] = new SqlFragment('LOWER(t.title) LIKE ' . $name, [$name => ['%' . mb_strtolower($word) . '%', SQLITE3_TEXT]]);
        }
        if ($words === []) {
            return $this->liveFileQuery->select(SqlFragment::raw('(1=0)'), $allocator);
        }
        $conditions = [];
        foreach ($tables as $table) {
            $titles = SqlFragment::merge(' OR ', ...$words);
            $conditions[] = new SqlFragment(
                sprintf('EXISTS (SELECT 1 FROM %s t WHERE t.media_file_id = mf.id AND t.title IS NOT NULL AND (%s))', $table, $titles->sql),
                $titles->bindings,
            );
        }

        return $this->liveFileQuery->select(SqlFragment::merge('', SqlFragment::raw('('), SqlFragment::merge(' OR ', ...$conditions), SqlFragment::raw(')')), $allocator);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $read = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($read);
        }
        $record = $read->getValue();
        $snapshot = $this->snapshot($taskRunFile, $record);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $file = $snapshot->getValue();

        $words = $this->titleWords();
        $inTheFile = $this->flagsInTheFile($taskRunFile, $file, $words);
        if ($inTheFile->isFailure()) {
            return $inTheFile;
        }
        $toMark = [];
        $already = [];
        $left = [];
        $audioCount = $file->streamCount(StreamKind::Audio);
        foreach ($file->tracks as $track) {
            if (!$this->looksAt($track) || !self::namesACommentary($track->title, $words)) {
                continue;
            }
            if ($track->flag('commentary') === TrackFlagState::KnownTrue
                || ($inTheFile->getValue()[MkvPropEditProcessor::trackKey($track->uid, $track->streamOrder + 1)]['commentary'] ?? null) === true) {
                $already[] = $track;
                continue;
            }
            $unsure = self::whyUnsure($track, $words, $audioCount);
            if ($unsure !== null) {
                $left[] = [$track, $unsure];
                continue;
            }
            $toMark[] = $track;
        }

        if ($toMark === [] && $left === []) {
            return ItemResult::unchanged($already === [] ? TaskSkip::of(self::NO_COMMENTARY_TITLE) : TaskSkip::of(self::ALREADY_MARKED));
        }
        if ($toMark === [] && $left !== []) {
            return ItemResult::unchanged(TaskSkip::fromNotes(self::ONLY_UNSURE, $this->leftNotes($left)));
        }
        if (!VideoContainers::has(VideoContainers::EDIT_TRACKS, $taskRunFile->getExtension())) {
            return ItemResult::skipped(TaskSkip::of(self::OTHER_CONTAINER));
        }

        $edit = new TrackPropertyEdit($file);
        foreach ($toMark as $track) {
            $edit->setFlag($track, 'commentary');
        }
        $dryRun = $this->runOptions->isDryRun();
        // The applier both decides and writes, in place for an MKV, so the claim comes first. A
        // dry run claims nothing.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $applied = $this->applier->apply($taskRunFile, $edit->entry(), $record, $dryRun)->log($this->resultHandler, __METHOD__);
        if ($applied->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applied);
        }
        if ($applied->isFailure()) {
            return Result::commandFailure('Could not mark the commentary tracks')->withCause($applied);
        }

        return match ($applied->getValue()) {
            // The file itself already holds every flag, which a MediaInfo too old to report
            // Matroska flags could not say.
            TrackEditDisposition::Completed => ItemResult::unchanged(TaskSkip::of(self::ALREADY_MARKED)),
            TrackEditDisposition::Skipped => ItemResult::skipped(self::skipped($taskRunFile, $edit->entry())),
            TrackEditDisposition::Changed => Result::successWithObject(
                ($dryRun ? (new ProcessOutcomeBuilder())->markWouldChange() : (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate())
                    ->report($this->markedReport($toMark, $left, $dryRun))
                    ->build(),
                $dryRun ? 'Dry run: would mark the commentary tracks.' : '',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /**
     * Why the applier left the file: a MOV with a flag or a language it cannot hold, which it names,
     * or another container that holds no commentary flag Tabularr writes.
     */
    private static function skipped(TaskRunFile $taskRunFile, TrackEditEntry $entry): TaskSkip
    {
        $unheld = MovTrackLimits::unheld($taskRunFile->getExtension(), TrackEditDefaultProjection::written($entry));

        return $unheld === null ? TaskSkip::of(self::OTHER_CONTAINER) : TaskSkip::of(self::MOV_CANNOT_HOLD, what: $unheld);
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->applier->cleanup();
    }

    /**
     * Whether a title names a commentary: it holds one of the words in any letter case.
     *
     * @param list<string> $words
     */
    public static function namesACommentary(string $title, array $words): bool
    {
        return self::wordIn($title, $words) !== null;
    }

    /**
     * Why the title alone cannot settle that a track is a commentary, or null when it can. The
     * Default track and the only audio track are what a player plays, so marking either would
     * guess against what the file says, and "No Commentary" names the track a commentary leaves.
     *
     * @param list<string> $words
     */
    public static function whyUnsure(TrackSnapshot $track, array $words, int $audioCount): ?string
    {
        $word = self::wordIn($track->title, $words);
        if ($word !== null && preg_match(self::NEGATION, mb_substr($track->title, 0, $word[1])) === 1) {
            return self::WHY_NEGATED;
        }
        if ($track->streamKind === StreamKind::Audio && $audioCount === 1) {
            return self::WHY_ONLY_AUDIO;
        }
        if ($track->flag('default') === TrackFlagState::KnownTrue) {
            return NameMark::fromStars('it is the *Default* ') . ($track->streamKind === StreamKind::Audio ? 'audio' : 'subtitle') . ' track';
        }

        return null;
    }

    /**
     * The first of the words the title holds, with where it starts in the title, or null.
     *
     * @param list<string> $words
     * @return array{0: string, 1: int}|null
     */
    private static function wordIn(string $title, array $words): ?array
    {
        $found = null;
        foreach ($words as $word) {
            $word = trim($word);
            $at = $word === '' ? false : mb_stripos($title, $word);
            if ($at !== false && ($found === null || $at < $found[1])) {
                $found = [$word, $at];
            }
        }

        return $found;
    }

    /**
     * The flags the file itself holds, as mkvmerge reads them, when MediaInfo could not report the
     * commentary flag of a track the run would mark, as MediaInfo before 26.05 reports no flag of a
     * Matroska track. Without them a track marked by an earlier run would be counted again. An
     * empty list where MediaInfo reports the flags, or no track names a commentary.
     *
     * @param list<string> $words
     * @return Result<array<array-key, array<string, bool|string|null>>>
     */
    private function flagsInTheFile(TaskRunFile $taskRunFile, TrackFileSnapshot $file, array $words): Result
    {
        $unknown = array_any($file->tracks, fn(TrackSnapshot $track): bool => $this->looksAt($track)
            && $track->flag('commentary') === TrackFlagState::Unknown
            && self::namesACommentary($track->title, $words));
        if (!$unknown || strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return Result::successWithArray([]);
        }
        $read = $this->trackProperties->read($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the track flags')->withCause($read);
        }

        return $read;
    }

    private function looksAt(TrackSnapshot $track): bool
    {
        return $track->streamKind === StreamKind::Audio || ($track->streamKind === StreamKind::Text && $this->includesSubtitles());
    }

    /** @return Result<TrackFileSnapshot> */
    private function snapshot(TaskRunFile $taskRunFile, \App\MediaInfo\Models\MediaInfoRecord $record): Result
    {
        $id = $taskRunFile->getMediaFileId();
        $file = $id !== null ? $this->files->findFileById($id)->log($this->resultHandler, __METHOD__) : null;
        if ($file?->isFailure() === true) {
            return Result::databaseFailure('The database did not answer about this file, so its tracks were left as they are.')
                ->withFailureReason(MessageAudience::Reader)->withCause($file)->withCategory(LogCategory::forClass(self::class));
        }
        $built = $this->snapshots->fromMediaInfo($record, $id ?? 0, $taskRunFile->getRealPath(), strtolower($taskRunFile->getExtension()), $file?->getValue()->originalLanguage ?? 'und')
            ->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks')->withCause($built);
        }

        return $built;
    }

    /**
     * @param list<TrackSnapshot> $marked
     * @param list<array{0: TrackSnapshot, 1: string}> $left
     */
    private function markedReport(array $marked, array $left, bool $dryRun): FileReport
    {
        $verb = $dryRun ? 'Would mark' : 'Marked';
        $noun = array_all($marked, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio)
            ? ['audio track', 'audio tracks'] : ['track', 'tracks'];
        $report = FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($marked), $noun[0], $noun[1]) . ' as commentary')
            ->withDetail(FileReportDetail::tags($verb, array_map(fn(TrackSnapshot $track): array => TrackLabel::of($this->languageUtils, $track), $marked), FileReportTagTone::Changed)
                ->withFormats(TrackLabel::formats($marked)));

        foreach (SkipNote::details($this->leftNotes($left)) as $line) {
            $report = $report->withDetail($line);
        }

        return $report;
    }

    /**
     * A note for each track the run left, with its cause and a line that names the track and says
     * why, and the step that marks it by hand.
     *
     * @param list<array{0: TrackSnapshot, 1: string}> $left
     * @return list<SkipNote>
     */
    private function leftNotes(array $left): array
    {
        return array_map(function (array $one): SkipNote {
            $line = FileReportDetail::text('Left ' . TrackLabel::line($this->languageUtils, $one[0]) . ' as it is, because ' . $one[1] . '.')
                ->withFormats([TrackLabel::format($one[0])]);
            $cause = match ($one[1]) {
                self::WHY_NEGATED => TaskSkip::of(self::NEGATED),
                self::WHY_ONLY_AUDIO => TaskSkip::of(self::ONLY_AUDIO),
                default => TaskSkip::of(self::DEFAULT_TRACK),
            };

            return new SkipNote($cause->withDetail($line), $line, self::MARK_BY_HAND);
        }, $left);
    }

    /** @return list<string> */
    private function titleWords(): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $word): string => trim(Cast::toString($word)), $this->taskRunOptions->getList('title_words', self::DEFAULT_TITLE_WORDS, false)),
            static fn(string $word): bool => $word !== '',
        ));
    }

    private function includesSubtitles(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('include_subtitles', self::DEFAULT_INCLUDE_SUBTITLES), self::DEFAULT_INCLUDE_SUBTITLES);
    }
}
