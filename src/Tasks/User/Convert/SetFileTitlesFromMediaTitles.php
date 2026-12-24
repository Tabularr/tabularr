<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackPropertyRecorder;

/**
 * Sets the title stored inside a video file, which some players show in place of the episode or
 * movie title and which often holds a release name, to the episode or movie title Tabularr holds,
 * or clears it, as the person chooses.
 *
 * The title comes from the library, through {@see TemplateContextSource}, the source Rename
 * Files reads its tokens from, so a file of two episodes takes both titles joined as Sonarr joins
 * them. A film's extra and a disc's own files keep their titles, because the film's title is not
 * theirs. A title whose only match is one TMDB or TVDB found by searching its name writes nothing
 * until a person confirms the match, as every task that writes a title's data into a file holds it.
 *
 * A Matroska file is edited where it stands by mkvpropedit, and its properties are stored first
 * so File History can put them back. Every other container is copied by FFmpeg with its streams as
 * they are and installs at once, as Remove Words from Track Titles installs it. The run stages
 * nothing, because the title it writes is the one the library holds, so there is nothing it could
 * be unsure of.
 */
#[Task(
    key                 : '49e33208',
    label               : 'Set File Titles from Media Titles',
    writesFiles         : true,
    schedulable         : Schedulable::Yes,
    triggerable         : Triggerable::Yes,
    keepsNoCopy         : true,
    fileHistoryRestores : true,
    description         : 'The title stored inside each video file is set to its episode or movie title, or cleared.',
    icon                : 'fa-quote-right',
    category            : 'edit',
    defaults            : [
        'include_extensions' => self::DEFAULT_INCLUDE_EXTS,
        'file_title'         => self::DEFAULT_FILE_TITLE,
        'episode_title_form' => self::DEFAULT_EPISODE_FORM,
        'add_movie_year'     => self::DEFAULT_ADD_MOVIE_YEAR,
    ],
    optionsSchema       : [
        [
            'key'         => 'file_title',
            'type'        => 'select',
            'label'       => 'File Title',
            'description' => NameMark::OPEN . 'Episode or Movie Title' . NameMark::CLOSE . ' writes the title Tabularr holds for the file. ' . NameMark::OPEN . 'No Title' . NameMark::CLOSE . ' clears the title, so a player shows the file name or its own title.',
            'options'     => [
                ['value' => self::TITLE_MEDIA, 'label' => 'Episode or Movie Title'],
                ['value' => self::TITLE_CLEAR, 'label' => 'No Title'],
            ],
        ],
        [
            'key'         => 'episode_title_form',
            'type'        => 'select',
            'label'       => 'Episode Title Form',
            'description' => NameMark::OPEN . 'Episode Title' . NameMark::CLOSE . ' writes the episode title alone, such as Pilot. ' . NameMark::OPEN . 'Series, Number, and Episode Title' . NameMark::CLOSE . ' writes it as Breaking Bad - S01E01 - Pilot.',
            'options'     => [
                ['value' => self::FORM_EPISODE, 'label' => 'Episode Title'],
                ['value' => self::FORM_SERIES_NUMBER_EPISODE, 'label' => 'Series, Number, and Episode Title'],
            ],
            'folded'      => true,
        ],
        [
            'key'         => 'add_movie_year',
            'type'        => 'checkbox',
            'label'       => 'Add Movie Years',
            'description' => 'A movie title is written with its year after it, such as Heat (1995).',
            'folded'      => true,
        ],
    ],
    mutatesFiles        : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes one title into the file, which ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . ' chooses, so the output holds nothing else a person could correct.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor            : [
        ToolFiles::MKV => [ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
    ],
    // Required Extensions was mkv, mp4, and m4v before version 3, when the task took MOV. A preset or
    // schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
)]
class SetFileTitlesFromMediaTitles extends AbstractBatchProcessor
{
    use SkipsSearchMatchedTitles;

    /** @var list<string> The containers whose header Edit Tracks edits, the same tools writing the title. */
    public const array DEFAULT_INCLUDE_EXTS = VideoContainers::EDIT_TRACKS;

    public const string TITLE_MEDIA = 'media';
    public const string TITLE_CLEAR = 'clear';
    public const string DEFAULT_FILE_TITLE = self::TITLE_MEDIA;

    public const string FORM_EPISODE = 'episode';
    public const string FORM_SERIES_NUMBER_EPISODE = 'series_number_episode';
    public const string DEFAULT_EPISODE_FORM = self::FORM_EPISODE;

    public const bool DEFAULT_ADD_MOVIE_YEAR = false;

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'The title stored in the file is already the one the run writes, or the file has no title and *File Title* is *No Title*.')]
    private const string ALREADY_SET = 'The file already has this title';

    #[SkipReason(when: 'The library holds no episode or movie title for the file, as for a file of a music library or a folder no library covers, or a file no scan matched to an episode.', blocked: true)]
    private const string NO_MEDIA_TITLE = 'Tabularr holds no episode or movie title for this file';

    #[SkipReason(when: "The file is a film's extra, such as a trailer, or one of a disc's own files, so the film's title is not its own.")]
    private const string NOT_ITS_OWN = "The movie title is not this file's own";

    public function __construct(
        Config                                 $config,
        LoggerInterface                        $logger,
        ResultHandler                          $resultHandler,
        private readonly MediaInfoService      $mediainfoService,
        private readonly TemplateContextSource $contexts,
        private readonly SearchMatchHolds      $searchMatchHolds,
        private readonly FfmpegProcessor       $ffmpegProcessor,
        private readonly MkvPropEditProcessor  $mkvPropEditProcessor,
        private readonly TrackPropertyRecorder $trackPropertyRecorder,
        private readonly TaskRunOptions        $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** A match a person confirmed between two runs counts in the next, so each batch asks again. */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->searchMatchSkips = [];
        $this->searchMatchFileSkips = [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $title = $this->wantedTitle($taskRunFile);
        if ($title instanceof Result) {
            return $title;
        }
        if ($title instanceof TaskSkip) {
            return ItemResult::skipped($title, 'No title of its own is held for the file.', LogLevel::Verbose);
        }

        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($read);
        }
        /** @var MediaInfoRecord $mediainfo */
        $mediainfo = $read->getValue();
        $current = trim((string) ($mediainfo->general->title ?? ''));
        if ($current === $title) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_SET));
        }

        $report = $this->report($current, $title, $this->runOptions->isDryRun());
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(),
                'Dry run: the file title would be ' . ($title === '' ? 'cleared.' : 'set.'),
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // The header edit happens from here, so the file is claimed now.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->logger->verbose('File title: ' . LogText::name($current) . ' → ' . LogText::name($title), LogCategory::forClass(self::CATEGORY));
        $applied = $this->isMatroska($taskRunFile) ? $this->applyWithMkvPropEdit($taskRunFile, $title) : $this->applyWithFfmpeg($taskRunFile, $title);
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

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        // FfmpegProcessor is a container singleton, so the next task finds its own default.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->cleanup();
        $this->mkvPropEditProcessor->clearTrackArguments();
    }

    /**
     * The title the file takes, an empty one for No Title, the skip of a file whose title Tabularr
     * does not hold, or the failure of a library that did not answer.
     *
     * @return string|TaskSkip|Result<never>
     */
    private function wantedTitle(TaskRunFile $taskRunFile): string|TaskSkip|Result
    {
        if ($this->taskRunOptions->get('file_title', self::DEFAULT_FILE_TITLE) === self::TITLE_CLEAR) {
            return '';
        }
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            return TaskSkip::of(self::NO_MEDIA_TITLE);
        }
        $held = $this->searchMatchFileSkip($this->searchMatchHolds, $mediaFileId);
        if ($held !== null) {
            return $held;
        }
        $loaded = $this->contexts->load([$mediaFileId], [])->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Result::databaseFailure('Could not read the title Tabularr holds for the file')->withCause($loaded);
        }
        /** @var array<int, TemplateContext> $contexts */
        $contexts = $loaded->getValue();
        $context = $contexts[$mediaFileId] ?? null;
        if ($context !== null && $context->print(FilenameTemplateEngine::FILM_ROLE_KEY) !== '') {
            return TaskSkip::of(self::NOT_ITS_OWN);
        }
        $title = $context === null ? '' : $this->titleOf($context);

        return $title === '' ? TaskSkip::of(self::NO_MEDIA_TITLE) : $title;
    }

    /** The title of an episode or a movie in the form the run asks for, or an empty one when the library holds none. */
    private function titleOf(TemplateContext $context): string
    {
        return match ($context->scope) {
            MediaKind::Series => $this->episodeTitle($context),
            MediaKind::Movie => $this->movieTitle($context),
            default => '',
        };
    }

    /**
     * The episode title, with the titles of a file of two or more episodes joined as Sonarr joins
     * them, such as `Part One + Part Two`. The longer form adds the series title and the numbers,
     * such as `Breaking Bad - S01E01 - Pilot`, `S01E01-E02` for two episodes in a row, or
     * `S01E04, E06` for two that are not.
     */
    private function episodeTitle(TemplateContext $context): string
    {
        $episode = $context->print('episodetitle');
        if ($episode === '' || $this->taskRunOptions->get('episode_title_form', self::DEFAULT_EPISODE_FORM) !== self::FORM_SERIES_NUMBER_EPISODE) {
            return $episode;
        }
        $season = $context->intOrNull('season');
        $first = $context->intOrNull('episode');
        $last = $context->intOrNull('lastepisode');
        $number = match (true) {
            $context->episodes !== []             => EpisodeCode::ofFile($context->episodes),
            $season === null || $first === null => '',
            default                              => EpisodeCode::range($season, $first, $last ?? $first),
        };

        return implode(' - ', array_values(array_filter([$context->print('seriestitle'), $number, $episode], static fn(string $part): bool => $part !== '')));
    }

    /** The movie title, with its year after it when the run asks for it and the library holds one. */
    private function movieTitle(TemplateContext $context): string
    {
        $title = $context->print('movietitle');
        $year = $context->intOrNull('releaseyear');
        $addYear = Cast::toBool($this->taskRunOptions->get('add_movie_year', self::DEFAULT_ADD_MOVIE_YEAR), self::DEFAULT_ADD_MOVIE_YEAR);

        return $title !== '' && $addYear && $year !== null && !str_contains($title, '(' . $year . ')') ? $title . ' (' . $year . ')' : $title;
    }

    /** What the run changed, for the task monitor: the title the file had and the one it takes. */
    private function report(string $current, string $title, bool $dryRun): FileReport
    {
        $verb = $dryRun ? 'Would set' : 'Set';
        $summary = $title === ''
            ? ($dryRun ? 'Would clear the file title' : 'Cleared the file title')
            : $verb . ' the file title to ' . $title;

        return FileReport::summary($summary)->withDetail(FileReportDetail::tags(
            $dryRun ? 'Would replace' : 'Replaced',
            [['text' => $current === '' ? 'no title' : $current]],
            FileReportTagTone::Removed,
        ));
    }

    private function isMatroska(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }

    /**
     * Writes the title in the file's header where it stands, or deletes it for No Title. The
     * file's properties are read first and stored with the run, so File History can put them back.
     *
     * @return Result<null>
     */
    private function applyWithMkvPropEdit(TaskRunFile $taskRunFile, string $title): Result
    {
        $this->mkvPropEditProcessor->clearTrackArguments();
        $this->mkvPropEditProcessor->setIsDryRun(false);
        // Finalizing records the edit, so MediaInfo is read again for a file whose header
        // changed. The processor is a container singleton, so the value is set rather than
        // inherited from the task before.
        $this->mkvPropEditProcessor->setFinalize(true);
        $this->mkvPropEditProcessor->setContainerTitle($title);

        $before = $this->trackPropertyRecorder->read($taskRunFile->getRealPath());
        if ($before->isFailure()) {
            $this->mkvPropEditProcessor->clearTrackArguments();

            return Result::commandFailure('Could not read the file title before the edit')->withCause($before);
        }
        $applied = $this->mkvPropEditProcessor->applyTrackProperties($taskRunFile)->log($this->resultHandler, __METHOD__);
        // A hard-linked file the policy skips goes up as the deferral it is.
        if ($applied->isFileInUseNoOp()) {
            return $applied;
        }
        if ($applied->isFailure()) {
            return MatroskaHeaderKeeper::failureOf('Could not write the file title', $applied);
        }
        /** @var array<array-key, array<string, bool|string|null>> $properties */
        $properties = $before->getValue();
        $this->trackPropertyRecorder->recordEdit($taskRunFile, $properties);

        return Result::success();
    }

    /**
     * Copies the file with FFmpeg, its streams as they are and its title set or cleared, and
     * installs the copy in the original's place, for the containers mkvpropedit cannot edit.
     *
     * @return Result<null>
     */
    private function applyWithFfmpeg(TaskRunFile $taskRunFile, string $title): Result
    {
        $this->ffmpegProcessor->setIsDryRun(false);
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setFinalize(false);
        $updated = $this->ffmpegProcessor->updateTrackTitles($taskRunFile, [['streamType' => 'g', 'newTitle' => $title]])->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return Result::commandFailure('Could not write the file title')->withCause($updated);
        }
        $finalized = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalized->isFailure()) {
            return Result::commandFailure('Could not install the edited file')->withCause($finalized);
        }

        return Result::success();
    }
}
