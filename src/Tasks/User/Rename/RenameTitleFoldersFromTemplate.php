<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\MovedAlong;

/**
 * Renames the title folders of series and movies that no Sonarr or Radarr manages with the
 * Naming Formats on the File Naming page, through {@see TitleFolderTemplateRename}, one result row
 * a title.
 *
 * It is the twin of {@see SyncTitleFolderName}, which has Sonarr or Radarr rename the folders of
 * the titles they manage, and it keeps that task's rules where they fit: a folder name kept on
 * purpose or shortened for Windows stays unless Rename Kept Folder Names is on, the
 * {@see TitleFolderNameOptions} change the name the format gives, a title row carries
 * the folder's new name, and the files of a moved folder each say they moved with it. It offers no
 * undo, as that task offers none. Every file of the title is checked for use before the folder
 * moves, so a title with a file in use waits, whole, for a retry.
 *
 * Keep Watch History saves the marks of the run's series before the first folder moves, as Rename
 * Files to Episode Order does, and the task that puts watch history back puts them on the files at
 * their new paths once the servers have read them.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key: 'dc7f9e6d',
    label: 'Rename Title Folders from Template',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable: Triggerable::Yes,
    renamesOnly: true,
    description: 'Series and movie folders that Sonarr or Radarr does not manage are renamed with the folder formats in the Naming Formats on the File Naming settings page. Two options replace special characters in the folder name and shorten a long title in it.',
    changeVerb: 'renamed',
    resultWords: ['noun' => 'title folder', 'nouns' => 'title folders'],
    icon: 'fa-folder-open',
    category: 'rename',
    defaults: ['skip_processed' => false, ...TitleFolderNameOptions::DEFAULTS, self::OPTION_RENAME_SEASONS => false, self::OPTION_RENAME_KEPT => false, self::SAVE_WATCH_HISTORY => true],
    optionsSchema: [
        ...TitleFolderNameOptions::FIELDS,
        [
            'key'         => self::OPTION_RENAME_SEASONS,
            'type'        => 'checkbox',
            'label'       => 'Rename Season Folders',
            'description' => 'Each numbered season folder in a series folder is renamed with the ' . NameMark::OPEN . 'Season Folder Format' . NameMark::CLOSE . ' too. A Specials folder keeps its name.',
            'folded'      => true,
        ],
        [
            'key'         => self::OPTION_RENAME_KEPT,
            'type'        => 'checkbox',
            'label'       => 'Rename Kept Folder Names',
            'description' => 'Folders whose folder names you kept on purpose in ' . NameMark::OPEN . 'Find Renamed Title Folders' . NameMark::CLOSE . ' are renamed too, and so are folders whose folder names ' . NameMark::OPEN . 'Shorten Long Paths for Windows' . NameMark::CLOSE . ', ' . NameMark::OPEN . 'Replace Special Characters' . NameMark::CLOSE . ', or ' . NameMark::OPEN . 'Shorten Long Titles' . NameMark::CLOSE . ' gave them.',
            'folded'      => true,
        ],
        [
            'key'         => self::SAVE_WATCH_HISTORY,
            'type'        => 'checkbox',
            'label'       => 'Keep Watch History',
            'description' => 'Watched state, counts, and positions are kept and put back after the rename.',
            'help'        => ['topic' => 'subject:rename-keeps-watch-history', 'label' => 'Why keep watch history?'],
        ],
    ],
    mutatesFiles: true,
    // The task moves folders, and a version tag is a change to a file name.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    sharedOptionDescriptions: [
        'ask_connections_to_rescan' => 'The media servers that show the library are asked to scan each new title folder.',
    ],
    notice: [
        'message' => 'The whole title folder moves, with every file in it, the files outside the current selection included.',
        'type' => 'warning',
    ],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
    reportUnit: ReportUnit::Title,
)]
class RenameTitleFoldersFromTemplate extends AbstractBatchProcessor implements RunStartProcessorInterface, RunCompletionProcessorInterface
{
    use StartsRunFromTitles;
    use LeavesFilesInNoTitleFolder;
    use SkipsSearchMatchedTitles;

    public const string OPTION_RENAME_SEASONS = 'rename_season_folders';

    public const string OPTION_RENAME_KEPT = 'rename_kept';

    public const string SAVE_WATCH_HISTORY = 'save_watch_history';

    #[SkipReason(when: 'A Sonarr or Radarr root folder holds the title, and Tabularr never moves the folder of a title a media manager manages, because the media manager would lose the title.')]
    private const string MANAGED = '{manager} manages this title, so *Rename Title Folders to Match Media Manager* renames its folder';

    #[SkipReason(when: 'The folder still has the name you kept on purpose in *Find Renamed Title Folders*, and *Rename Kept Folder Names* is off.')]
    private const string KEPT = 'The folder name is kept on purpose';

    #[SkipReason(when: 'The folder still has the shorter name *Shorten Long Paths for Windows* gave it so that its files fit a Windows path, and *Rename Kept Folder Names* is off.')]
    private const string SHORTENED = '*Shorten Long Paths for Windows* shortened the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder still has the folder name that *Replace Special Characters* or *Shorten Long Titles* gave it in an earlier run, and this run has that option and *Rename Kept Folder Names* off.')]
    private const string GIVEN_BY_OPTION = '{option} gave the folder name, which is kept on purpose';

    #[SkipReason(when: '*Replace Special Characters* or *Shorten Long Titles* would give two titles of the run the same folder name in one folder, so both keep their own. The details name the other title\'s folder.', blocked: true)]
    private const string SAME_NEW_NAME = 'Another title of this run would get the same folder name';

    #[SkipReason(when: 'No file of the title has a library record, as when no library scan has found it yet, so the format has no title or year to fill in.', blocked: true)]
    private const string NOT_IN_LIBRARY = 'The title is not in the library';

    #[SkipReason(when: 'The title is neither a series nor a movie, such as an album or a title in a library of other videos, which no folder format names.')]
    private const string NO_FORMAT = 'No folder format names this kind of title';

    #[SkipReason(when: 'The folder format gives the folder no name a folder can have, as when it uses an episode number. The details say why.', blocked: true)]
    private const string NO_NAME = 'The folder format gives this title no folder name';

    #[SkipReason(when: 'The folder name holds an ID tag that a media server showing the library matches the title by, and the new name would not, so the server could match it to another work. The details say how to add the ID to the folder format.', blocked: true)]
    private const string DROPS_ID = 'The new folder name drops the ID a media server reads';

    #[SkipReason(when: 'Watch history could not be saved, so no folder is renamed. The cause follows the reason.', blocked: true)]
    private const string NOT_SAVED = 'Watch history could not be saved';

    #[SkipReason(when: '*Set Episode Order in Media Servers*, a .plexmatch task, or a rename to an order works on the series. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'The run is over several series, and the marks of this one could not be read again right before its turn, so its folder keeps its name. The cause follows the reason.', blocked: true)]
    private const string NOT_READ_AGAIN = 'Its watch history could not be read again';

    #[SkipReason(when: 'The title folder and its season folders already have the names the formats give.')]
    private const string ALREADY_NAMED = 'The folder already has the name of its folder format';

    /** The titles of the run that would share a new name, worked out before the first rename while an option changes names. */
    private SharedFolderNames $sharedNames;

    /** The run that keeps the series' watch history, or null when it keeps none. */
    private ?EpisodeRenameRun $run = null;

    /** Why the run's watch history could not be saved, which keeps every folder where it is. */
    private ?string $notSaved = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TitleFolderTemplateRename $folders,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TitleFolderNameOptions $nameOptions,
        private readonly MediaFileRepository $mediaFiles,
        private readonly TaskDeadline $deadline,
        private readonly EpisodeRenameRunFactory $runs,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->sharedNames = SharedFolderNames::none();
    }

    /**
     * Works out the name of every title of the run before the first folder is renamed, while an
     * option changes names, because two titles that would get the same name both keep their own,
     * and saves the watch history of the titles whose folders move while Keep Watch History is on,
     * so one save holds them all.
     */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->sharedNames = SharedFolderNames::none();
        $this->run = null;
        $this->notSaved = null;
        $keepsWatchHistory = $this->option(self::SAVE_WATCH_HISTORY, true) && !$this->runOptions->isDryRun();
        if (!$this->nameOptions->any() && !$keepsWatchHistory) {
            return;
        }
        // A title folder's files are all in the folder, so its first file says whether it is one.
        $count = 0;
        foreach ($titles->titles() as $title) {
            $count += $this->folders->titlePathOf($title->firstFile) !== '' ? 1 : 0;
        }
        $newPaths = [];
        $moving = [];
        $planned = 0;
        foreach ($titles->titles() as $title) {
            $titlePath = $this->folders->titlePathOf($title->firstFile);
            if ($titlePath === '') {
                continue;
            }
            if ($this->deadline->stopAsked() || $this->deadline->runLimitReached()) {
                return;
            }
            if ($report !== null) {
                $report(sprintf('Working out the new folder name of title %s of %s…', CountFormatter::format(++$planned), CountFormatter::format($count)));
            }
            $titleFiles = $titles->filesOf([$title->titlePath]);
            if ($titleFiles === []) {
                continue;
            }
            $plan = $this->planOf($titlePath, $this->fileIdsOf($titleFiles));
            if ($plan->state === TitleFolderTemplateState::Changes && $plan->renamesTitleFolder()) {
                $newPaths[$plan->titlePath] = $plan->newTitlePath();
            }
            if ($plan->state === TitleFolderTemplateState::Changes || $plan->state === TitleFolderTemplateState::InUse) {
                $moving[] = $plan->titlePath;
            }
        }
        if ($this->nameOptions->any()) {
            $this->sharedNames = SharedFolderNames::among($newPaths);
        }
        if ($keepsWatchHistory && $moving !== []) {
            $this->keepWatchHistory($moving);
        }
    }

    /**
     * Saves the watch history of the series whose folders the run moves. A movie keeps its marks,
     * because its server finds it by its IDs, and a save reads the episodes of a series alone.
     *
     * @param list<string> $titlePaths
     */
    private function keepWatchHistory(array $titlePaths): void
    {
        $run = $this->runs->create();
        $begun = $run->beginFolders($titlePaths, SeriesWriters::RENAME_TITLE_FOLDERS)->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure()) {
            $this->notSaved = ReaderMessage::of($begun);
            return;
        }
        $this->run = $run;
        if ($run->unsaved() !== []) {
            $this->logger->warning('The watch history of ' . ListWords::joined($run->unsaved()) . ' cannot be read, so it is not saved and not put back.', LogCategory::forClass(self::class));
        }
        foreach ($run->notPermitted() as $server) {
            $this->logger->warning('The watch history of ' . $server . ' is saved and not put back, because Allow Writing Watch History is off in its connection.', LogCategory::forClass(self::class));
        }
    }

    /** Leaves what is owed to the task that puts watch history back. */
    #[\Override]
    public function afterRun(): void
    {
        $this->run?->release();
        $this->run = null;
    }

    /** The title folder the run's start reads a file under, for {@see StartsRunFromTitles}. */
    protected function runStartTitleOf(string $file): string
    {
        return $this->folders->titlePathOf($file);
    }

    /**
     * The library ID of the first of these files that has one, which is all a plan of the title
     * folder reads.
     *
     * @param non-empty-list<string> $paths
     * @return list<int>
     */
    private function fileIdsOf(array $paths): array
    {
        foreach ($paths as $path) {
            $row = $this->mediaFiles->findLiveFileByPath($path)->log($this->resultHandler, __METHOD__);
            $id = $row->isSuccess() ? RowCast::int($row->getValue()['media_file_id'] ?? null) : 0;
            if ($id > 0) {
                return [$id];
            }
        }

        return [];
    }

    /** @param list<int> $mediaFileIds */
    private function planOf(string $titlePath, array $mediaFileIds): TitleFolderTemplatePlan
    {
        return $this->folders->plan($titlePath, $mediaFileIds, $this->option(self::OPTION_RENAME_KEPT), $this->option(self::OPTION_RENAME_SEASONS), $this->nameOptions);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $files = $batch->getTaskRunFiles();
        if ($files === []) {
            return;
        }
        $noFolder = self::noTitleFolder($this->folders->placeOf($files[0]->getRealPath()));
        if ($noFolder !== null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport($noFolder));
            return;
        }
        $titlePath = $this->folders->titlePathOf($files[0]->getRealPath());

        // The whole folder moves, so a safety policy on any file in it decides.
        $refusal = $this->folderRefusal($titlePath)->log($this->resultHandler, __METHOD__);
        if ($refusal->isFailure()) {
            $failure = Result::databaseFailure('Could not read the safety policies')->withCause($refusal);
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::failure($failure)), $titlePath);
            return;
        }
        $protected = $refusal->getValue();
        if ($protected !== null) {
            $this->setOutcomes($batch, $protected, $titlePath);
            return;
        }

        $plan = $this->planOf($titlePath, array_values(array_map(static fn($file): int => $file->getMediaFileId() ?? 0, $files)));
        $this->logger->debug('beforeBatch: ' . LogText::path($titlePath) . ' is ' . $plan->state->value, LogCategory::forClass(self::class));
        $kept = $this->keptOutcome($plan);
        if ($kept !== null) {
            if ($plan->state === TitleFolderTemplateState::AlreadyNamed && $this->nameOptions->any() && !$this->runOptions->isDryRun()) {
                $this->folders->keepName($plan)->log($this->resultHandler, __METHOD__);
            }
            $this->setOutcomes($batch, $kept, $titlePath);
            return;
        }
        if ($this->notSaved !== null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_SAVED)->withDetail(FileReportDetail::text($this->notSaved))), $titlePath);
            return;
        }
        $other = $this->sharedNames->otherThan($titlePath);
        if ($other !== null && $plan->renamesTitleFolder()) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::SAME_NEW_NAME)
                ->withDetail(FileReportDetail::text(sprintf('This folder and the folder %s would both be named %s.', $other, $plan->newName ?? '')))), $titlePath);
            return;
        }
        // The folder takes every file in it along, the files outside the run's selection included,
        // so the run holds each of them while it moves, and waits for one another run is changing.
        $claimed = $this->claimFolder($titlePath, static fn(): array => MovedAlong::filesBelow($titlePath));
        if ($claimed->isFailure()) {
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::failure($claimed)), $titlePath);
            return;
        }
        $claim = $claimed->getValue();
        if (!$claim->isHeld()) {
            $this->logger->info('Deferred the title folder ' . LogText::path($titlePath) . ': ' . TitleFolderFileUse::heldSentence($titlePath, $claim), LogCategory::forClass(self::class));
            $this->setOutcomes($batch, TitleFolderFileUse::heldByAnotherRun($titlePath, $claim), $titlePath);
            return;
        }
        try {
            $turn = $this->turnRefusal($titlePath);
            if ($turn !== null) {
                $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport($turn), $titlePath);
                return;
            }
            $this->renameFolder($batch, $titlePath, $plan);
        } finally {
            $this->releaseFolder($claim);
        }
    }

    /**
     * Why the folder of a title whose watch history the run keeps may not move: another task works
     * on the series, or its marks could not be read again right before its turn. A title the run
     * saved nothing of, as a movie, moves without a turn.
     */
    private function turnRefusal(string $titlePath): ?TaskSkip
    {
        if ($this->run === null || $this->runOptions->isDryRun() || !$this->run->holds($titlePath)) {
            return null;
        }
        $turn = $this->run->turn($titlePath);
        $why = FileReportDetail::text(ReaderMessage::of($turn));

        return match (true) {
            $turn->isSuccess()        => null,
            $turn->isRuntimeFailure() => TaskSkip::of(self::BUSY)->withDetail($why),
            default                   => TaskSkip::of(self::NOT_READ_AGAIN)->withDetail($why),
        };
    }

    /** Renames the folder the run holds, unless another program is using a file in it. */
    private function renameFolder(BatchContext $batch, string $titlePath, TitleFolderTemplatePlan $plan): void
    {
        if ($this->runOptions->isCheckFileUse() && $this->folders->holdIfInUse($plan) && $plan->inUsePath !== null && $plan->inUseVerdict !== null) {
            $this->setOutcomes($batch, TitleFolderFileUse::deferral($plan->inUsePath, $plan->inUseVerdict), $titlePath);
            return;
        }
        if ($this->runOptions->isDryRun()) {
            $this->setOutcomes($batch, ProcessOutcome::wouldChange()->withReport(FileReport::summary($plan->summary(true))), $titlePath, $plan);
            return;
        }
        $moved = $this->folders->move($plan, $this->runOptions->isAskConnectionsToRescan(), $this->run);
        if ($moved->isFailure()) {
            $failure = Result::fileSystemFailure('The title folder was not renamed')->withCause($moved);
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::failure($failure)), $titlePath);
            return;
        }
        $this->setOutcomes($batch, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::titleFolderRenamed($plan->newName ?? basename($titlePath)))
            ->report(FileReport::summary($plan->summary(false)))
            ->build(), $titlePath, $plan);
    }

    /** The outcome of a title whose folder keeps its name, or null when the plan renames it. */
    private function keptOutcome(TitleFolderTemplatePlan $plan): ?ProcessOutcome
    {
        return match ($plan->state) {
            TitleFolderTemplateState::Changes, TitleFolderTemplateState::InUse => null,
            TitleFolderTemplateState::Managed           => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::MANAGED, manager: $plan->manager)),
            TitleFolderTemplateState::Kept              => ProcessOutcome::unchanged(TaskSkip::of(self::KEPT)),
            TitleFolderTemplateState::Shortened         => ProcessOutcome::unchanged(TaskSkip::of(self::SHORTENED)),
            TitleFolderTemplateState::GivenByOption     => ProcessOutcome::unchanged(TaskSkip::of(self::GIVEN_BY_OPTION, option: $plan->detail)),
            TitleFolderTemplateState::NoTitleFolder     => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::IN_LIBRARY_FOLDER)),
            TitleFolderTemplateState::NotInLibrary      => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_IN_LIBRARY)),
            TitleFolderTemplateState::MatchNotConfirmed => ProcessOutcome::skipped()->withReport($this->searchMatchSkipFor($plan->detail)),
            TitleFolderTemplateState::NoFormat          => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FORMAT)),
            TitleFolderTemplateState::FormatGivesNoName => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_NAME)->withDetail(FileReportDetail::text($plan->detail))),
            TitleFolderTemplateState::DropsId           => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::DROPS_ID)->withDetail(FileReportDetail::text($plan->detail))),
            TitleFolderTemplateState::AlreadyNamed      => ProcessOutcome::unchanged(TaskSkip::of(self::ALREADY_NAMED)),
            TitleFolderTemplateState::TargetExists      => ProcessOutcome::failed()->withReport(FileReport::summary('The new folder name is taken')->withDetail(FileReportDetail::text($plan->detail))),
            TitleFolderTemplateState::LibraryUnread     => ProcessOutcome::failed()->withReport(FileReport::summary('The library could not be read')->withDetail(FileReportDetail::text($plan->detail))),
        };
    }

    /**
     * The title's row carries the outcome, named by the title folder, with the folder's new name
     * when it is renamed, and each file of the title carries the same outcome. A rename moves every
     * file with its folder, so each file says so and keeps the change in its own history.
     */
    private function setOutcomes(BatchContext $batch, ProcessOutcome $outcome, string $titlePath = '', ?TitleFolderTemplatePlan $plan = null): void
    {
        $files = $batch->getTaskRunFiles();
        if ($files === []) {
            return;
        }
        $report = $outcome->report;
        if ($report !== null) {
            $unitReport = $titlePath !== '' ? $report->withSubject(basename($titlePath)) : $report;
            if ($plan !== null && $plan->renamesTitleFolder()) {
                $unitReport = $unitReport->withDetail(FileReportDetail::tags(RenameReport::NEW_NAME, [['text' => $plan->newName ?? '']], FileReportTagTone::Changed));
            }
            if ($plan !== null && $plan->seasons !== []) {
                $unitReport = $unitReport->withDetail(FileReportDetail::tags('Season folders', array_map(
                    static fn(array $season): array => ['text' => $season['new'], 'title' => 'From ' . basename($season['old'])],
                    $plan->seasons,
                ), FileReportTagTone::Changed));
            }
            $this->reportUnit($files[0], $unitReport);
        }
        if (!$outcome->changed && !$outcome->wouldChange) {
            foreach ($files as $file) {
                $batch->setOutcome($file, $outcome);
            }
            return;
        }
        $moved = $outcome->withReport(FileReport::summary($outcome->wouldChange ? 'Would move with the title folder' : 'Moves with the title folder'));
        foreach ($files as $file) {
            $batch->setOutcome($file, $moved);
        }
    }

    private function option(string $key, bool $default = false): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }
}
