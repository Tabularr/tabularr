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
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use App\Tasks\Batch\Models\BatchContext;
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
use App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode;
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
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditDefaultProjection;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackLabel;
use App\Tasks\TrackEdit\TrackPropertyEdit;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\UndeterminedLanguage;
use App\Tasks\TrackEdit\UndeterminedLanguageFinder;

/**
 * Gives an audio track tagged undetermined, or tagged with no language, a language that something
 * confirms: the title's original language, where {@see UndeterminedLanguageFinder} finds it and a
 * media manager confirms it, or the language the speech language model hears in the track.
 *
 * Without the model, a track's language comes from what the library knows of its title alone, and
 * a dub in another language looks the same. A run therefore sets only a language a media manager
 * confirms, and lists every other undetermined track with the language it found, if any, and why
 * it left the track. With Allow Unconfirmed Languages on, it also sets a language nothing confirms
 * but nothing names another for, which a person turns on after reading what a dry run lists, and
 * the dry run's check boxes leave out a file whose track is a dub.
 *
 * With the model installed on Settings, Media Tools, which only a person does, every run listens to
 * each undetermined track through {@see SpokenLanguageListener}, because hearing the speech is how
 * the task tells a track's language best, and the install is the person's choice to have it. A
 * language the model hears confirms the track, the original language or another, and a track where
 * the model and a source name different languages is left and listed with both.
 *
 * The edit goes through {@see TrackEditApplier}, as an Edit Tracks edit of the language alone
 * does: in place with mkvpropedit for an MKV, which File History puts back, and as a new version
 * of the file for an MP4 or an M4V.
 */
#[Task(
    key          : 'cf3a9da4',
    label        : 'Set Languages of Undetermined Audio Tracks',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    keepsNoCopy  : true,
    fileHistoryRestores: true,
    description  : 'An audio track tagged undetermined takes the title\'s original language when a media manager confirms it, or the language it speaks when the speech language model from ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' hears it, in MKV, MP4, M4V, and MOV files. Every other undetermined track is listed with why it was left.',
    icon         : 'fa-earth-europe',
    category     : 'audio',
    changeVerb   : 'tagged',
    defaults     : [
        'include_extensions' => VideoContainers::EDIT_TRACKS,
        'set_unconfirmed'    => self::DEFAULT_SET_UNCONFIRMED,
    ],
    optionsSchema: [
        [
            'key'         => 'set_unconfirmed',
            'type'        => 'checkbox',
            'label'       => 'Allow Unconfirmed Languages',
            'description' => 'A track also takes the original language when nothing confirms it but nothing names another language, such as the only audio track of a file no media manager lists.',
            'warning'     => 'A dub takes the original language too, because Tabularr cannot hear which language a track speaks. Run a dry run first and clear the check box of each file whose track is a dub.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes the languages it worked out into the tracks. A wrong one is corrected in ' . NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' once the output is accepted.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor: [
        'An MKV' => [ExternalTool::MkvPropEdit],
        'An MP4 or M4V' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    models: [TaskModel::SpeechLanguage],
    // Required Extensions was mkv, mp4, and m4v before version 3, when the task took MOV. A preset or
    // schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    searchTerms: ['detect language'],
)]
class SetUndeterminedAudioLanguages extends AbstractBatchProcessor
{
    use SkipsAudioFfmpegCannotDecode;

    /** A language nothing confirms could be a dub's, so a run sets one only when a person asks. */
    public const bool DEFAULT_SET_UNCONFIRMED = false;

    #[SkipReason(when: 'Every audio track of the file names its language.')]
    private const string NONE_UNDETERMINED = 'No audio track is undetermined';

    #[SkipReason(when: 'The file has undetermined audio tracks, none of them takes a language in this run, and the tracks give different reasons. A line for each track says which. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string EVERY_TRACK_LEFT = 'Left {count} undetermined audio tracks, for {reasons} different reasons';

    #[SkipReason(when: 'Tabularr heard a language in each undetermined audio track, and a media manager or the title\'s original language names another.', blocked: true)]
    private const string HEARD_ANOTHER = 'The language Tabularr heard is not the one the library names';

    #[SkipReason(when: 'Nothing names a language for any undetermined audio track, such as a commentary, a title with no original language in the library, or several undetermined tracks of which only one can be in the original language.', blocked: true)]
    private const string NOT_TOLD = 'Tabularr cannot tell the language of the undetermined audio';

    #[SkipReason(when: 'The title\'s original language is known, and a media manager lists the file in another language, so each undetermined audio track could be a dub.', blocked: true)]
    private const string ANOTHER_NAMED = "A media manager names another language than the title's original language";

    #[SkipReason(when: 'Each undetermined audio track may be in the title\'s original language, and nothing confirms it: no media manager lists the file in that language, and the speech language model is not installed or heard nothing. *Allow Unconfirmed Languages* sets it.', blocked: true)]
    private const string UNCONFIRMED = "Nothing confirms that the undetermined audio is in the title's original language";

    #[SkipReason(when: 'The file is not an MKV, an MP4, an M4V, or a MOV, which are the containers whose track languages Tabularr can write.', blocked: true)]
    private const string OTHER_CONTAINER = 'Track languages are set in MKV, MP4, M4V, and MOV files only. Convert this video to MKV first';

    #[SkipReason(when: 'The file is a MOV, and the change needs a language that QuickTime\'s own table of languages does not hold, or a *Forced*, *Hearing Impaired (SDH)*, *Visually Impaired (AD)*, or *Commentary* flag, none of which a MOV holds.', blocked: true)]
    private const string MOV_CANNOT_HOLD = 'A MOV file cannot hold {what}. Convert this video to MKV first';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfo,
        private readonly TrackSnapshotService $snapshots,
        private readonly MediaFileRepository $files,
        private readonly MediaManagerSatelliteRepository $managerFiles,
        private readonly UndeterminedLanguageFinder $finder,
        private readonly TrackEditApplier $applier,
        private readonly LanguageUtils $languageUtils,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly SpokenLanguageListener $listener,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Whether the speech language model is installed, read once per run, or null before the first file. */
    private ?bool $modelInstalled = null;

    /**
     * Says once, before the first file, that installing the speech language model would let the
     * run confirm more tracks, when it is not installed.
     */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        if ($this->modelInstalled !== null) {
            return;
        }
        $this->modelInstalled = $this->listener->isInstalled();
        if (!$this->modelInstalled) {
            $this->logger->info(self::NO_MODEL_NOTE, LogCategory::forClass(self::class));
        }
    }

    /** What a run without the speech language model says once. */
    public const string NO_MODEL_NOTE = 'The speech language model is not installed. Installing it on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' lets this task hear which language a track speaks, so it can confirm more tracks.';

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** The videos with an audio track tagged with no language or `und`, as {@see processItem()} reads each tag. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select(SqlFragment::raw(
            "EXISTS (SELECT 1 FROM mediainfo_audio_tracks ma WHERE ma.media_file_id = mf.id AND (ma.language IS NULL OR TRIM(ma.language) = '' OR LOWER(TRIM(ma.language)) = 'und'))",
        ), $allocator);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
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
        $id = $taskRunFile->getMediaFileId();
        $managerLanguages = $id === null ? [] : ($this->managerFiles->findFileByMediaFileId($id)->languages ?? []);

        $answers = $this->finder->find($file, array_values(array_map(Cast::toString(...), $managerLanguages)), PathNormalizer::baseName($taskRunFile->getRealPath()));
        if ($answers === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NONE_UNDETERMINED));
        }
        if ($this->modelInstalled ??= $this->listener->isInstalled()) {
            $listened = $this->listenedTo($answers, $file, $taskRunFile->getRealPath(), $record->general->duration ?? 0.0);
            if ($listened->isFailure()) {
                return Result::commandFailure('Could not hear the language of the audio tracks')->withCause($listened);
            }
            $answers = $listened->getValue();
        }
        $setUnconfirmed = $this->setsUnconfirmed();
        $set = array_values(array_filter($answers, static fn(UndeterminedLanguage $answer): bool => $answer->isSet($setUnconfirmed)));
        $left = array_values(array_filter($answers, static fn(UndeterminedLanguage $answer): bool => !$answer->isSet($setUnconfirmed)));
        if ($set === [] && $left !== []) {
            return ItemResult::unchanged(TaskSkip::fromNotes(self::EVERY_TRACK_LEFT, $this->leftNotes($left, $setUnconfirmed)));
        }
        if (!VideoContainers::has(VideoContainers::EDIT_TRACKS, $taskRunFile->getExtension())) {
            return ItemResult::skipped(TaskSkip::of(self::OTHER_CONTAINER));
        }

        $edit = new TrackPropertyEdit($file);
        foreach ($set as $answer) {
            $edit->setLanguage($answer->track, (string) $answer->language);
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
            return Result::commandFailure('Could not set the track languages')->withCause($applied);
        }

        return match ($applied->getValue()) {
            TrackEditDisposition::Completed => ItemResult::unchanged(TaskSkip::of(self::NONE_UNDETERMINED)),
            TrackEditDisposition::Skipped => ItemResult::skipped(self::skipped($taskRunFile, $edit->entry())),
            TrackEditDisposition::Changed => Result::successWithObject(
                ($dryRun ? (new ProcessOutcomeBuilder())->markWouldChange() : (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate())
                    ->report($this->setReport($set, $left, $dryRun, $setUnconfirmed))
                    ->build(),
                $dryRun ? 'Dry run: would set the track languages.' : '',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /**
     * Each answer after the speech language model listened to its track.
     *
     * @param list<UndeterminedLanguage> $answers
     * @return Result<list<UndeterminedLanguage>>
     */
    private function listenedTo(array $answers, TrackFileSnapshot $file, string $path, float $seconds): Result
    {
        // FFmpeg names an audio track by its place among the file's audio tracks.
        $audio = array_values(array_filter($file->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio));
        usort($audio, static fn(TrackSnapshot $a, TrackSnapshot $b): int => $a->streamOrder <=> $b->streamOrder);
        $listened = [];
        foreach ($answers as $answer) {
            $index = array_search($answer->track, $audio, true);
            if ($index === false) {
                $listened[] = $answer;
                continue;
            }
            $heard = $this->listener->listen($path, $index, $seconds)->log($this->resultHandler, __METHOD__);
            if ($heard->isFailure()) {
                return Result::commandFailure('Could not hear the language of an audio track')->withCause($heard);
            }
            $listened[] = $this->finder->withHeard($answer, $heard->getValue());
        }

        return Result::successWithArray($listened, '');
    }

    /**
     * Why the applier left the file: a MOV with a language or a flag it cannot hold, which it names,
     * or another container whose track languages Tabularr does not write.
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

    /** @return Result<TrackFileSnapshot> */
    private function snapshot(TaskRunFile $taskRunFile, MediaInfoRecord $record): Result
    {
        $id = $taskRunFile->getMediaFileId();
        // A file the database did not answer about fails rather than reading as one whose title
        // has no original language, which would leave its tracks for the wrong reason.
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
     * @param list<UndeterminedLanguage> $set
     * @param list<UndeterminedLanguage> $left
     */
    private function setReport(array $set, array $left, bool $dryRun, bool $setUnconfirmed): FileReport
    {
        $verb = $dryRun ? 'Would set' : 'Set';
        $languages = array_values(array_unique(array_map(fn(UndeterminedLanguage $answer): string => TrackLabel::language($this->languageUtils, (string) $answer->language), $set)));
        $report = FileReport::summary(sprintf(
            '%s the language of %s to %s',
            $verb,
            CountFormatter::withNoun(count($set), 'audio track', 'audio tracks'),
            implode(' and ', $languages),
        ))->withDetail(FileReportDetail::tags($verb, array_map(fn(UndeterminedLanguage $answer): array => [
            'text' => TrackLabel::language($this->languageUtils, (string) $answer->language),
            'title' => TrackLabel::place($answer->track) . '. ' . self::confirmation($answer),
        ], $set), FileReportTagTone::Changed)->withFormats(array_map(static fn(UndeterminedLanguage $answer): array => TrackLabel::format($answer->track), $set)));
        foreach ($set as $answer) {
            if (!$answer->confirmed) {
                $report = $report->withDetail(FileReportDetail::text(
                    ($dryRun ? 'Would set ' : 'Set ') . TrackLabel::place($answer->track) . ' to ' . TrackLabel::language($this->languageUtils, (string) $answer->language)
                    . ', which nothing confirms, because ' . $answer->why . '.',
                )->withFormats([TrackLabel::format($answer->track)]));
            }
        }

        foreach (SkipNote::details($this->leftNotes($left, $setUnconfirmed)) as $line) {
            $report = $report->withDetail($line);
        }

        return $report;
    }

    /** What confirms the language a track takes, as the tag's tooltip says it. */
    private static function confirmation(UndeterminedLanguage $answer): string
    {
        return match (true) {
            $answer->heard !== null && $answer->managerConfirmed => 'The media manager lists the file in this language, and Tabularr heard it in the track',
            $answer->heard !== null => 'Tabularr heard this language in the track',
            $answer->confirmed => 'The media manager lists the file in this language',
            default => 'Nothing confirms this language',
        };
    }

    /**
     * A note for each track the run left, with its cause, a line that says why and names the
     * language Tabularr found for it, if any, and the step that sets a language nothing confirms.
     *
     * @param list<UndeterminedLanguage> $left
     * @return list<SkipNote>
     */
    private function leftNotes(array $left, bool $setUnconfirmed): array
    {
        $notes = [];
        foreach ($left as $answer) {
            $track = TrackLabel::place($answer->track);
            [$cause, $line, $step] = match (true) {
                $answer->disagrees() => [TaskSkip::of(self::HEARD_ANOTHER), 'Left ' . $track . ' undetermined. Tabularr heard ' . TrackLabel::language($this->languageUtils, (string) $answer->heard)
                    . ' in it, but ' . $answer->why . '.', ''],
                $answer->language === null => [TaskSkip::of(self::NOT_TOLD), 'Left ' . $track . ' undetermined, because ' . $answer->why . '.', ''],
                $answer->contradicted => [TaskSkip::of(self::ANOTHER_NAMED), 'Left ' . $track . ' undetermined. The title\'s original language is '
                    . TrackLabel::language($this->languageUtils, $answer->language) . ', but ' . $answer->why . '.', ''],
                default => [TaskSkip::of(self::UNCONFIRMED), 'Left ' . $track . ' undetermined. It may be in ' . TrackLabel::language($this->languageUtils, $answer->language)
                    . ', the title\'s original language, but ' . $answer->why . '.', $this->unconfirmedStep($setUnconfirmed)],
            };
            if ($answer->listened && $answer->heard === null) {
                $line .= ' Tabularr could not hear its language, because ' . $answer->heardWhy . '.';
            }
            $detail = FileReportDetail::text($line)->withFormats([TrackLabel::format($answer->track)]);
            $notes[] = new SkipNote($cause->withDetail($detail), $detail, $step);
        }

        return $notes;
    }

    /**
     * What sets the language of a track nothing confirms: the speech language model, which hears it,
     * while it is not installed, and Allow Unconfirmed Languages while it is off.
     */
    private function unconfirmedStep(bool $setUnconfirmed): string
    {
        return trim(($this->modelInstalled === false ? 'The speech language model, which ' . NameMark::of(SettingsPath::Tools->value) . ' installs, hears the language of such a track.' : '')
            . ($setUnconfirmed ? '' : ' *Allow Unconfirmed Languages* sets the original language on such a track.'));
    }

    private function setsUnconfirmed(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('set_unconfirmed', self::DEFAULT_SET_UNCONFIRMED), self::DEFAULT_SET_UNCONFIRMED);
    }
}
