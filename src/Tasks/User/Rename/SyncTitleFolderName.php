<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\Paths\TitleFolderPlace;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaManager\TitleFolders\WrongTitleHeldNotice;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Processors\StoppedTitleFolderMoves;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Manage\MovedAlong;

#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key: '79c42c09',
    label: 'Rename Title Folders to Match Media Manager',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    renamesOnly : true,
    description: 'Series and movie folders are renamed to the folder names that Sonarr or Radarr suggests. Two options replace special characters in the folder name and shorten a long title in it.',
    changeVerb: 'renamed',
    resultWords: ['noun' => 'title folder', 'nouns' => 'title folders'],
    icon: 'fa-folder',
    category: 'rename',
    defaults: ['skip_processed' => false, ...TitleFolderNameOptions::DEFAULTS, self::OPTION_RENAME_KEPT => false, self::SAVE_WATCH_HISTORY => true],
    optionsSchema: [
        ...TitleFolderNameOptions::FIELDS,
        [
            'key'         => self::OPTION_RENAME_KEPT,
            'type'        => 'checkbox',
            'label'       => 'Rename Kept Folder Names',
            'description' => 'Folders whose folder names you kept on purpose in Find Renamed Title Folders are renamed too, and so are folders whose folder names Shorten Long Paths for Windows, Replace Special Characters, or Shorten Long Titles gave them. When the option is off, a folder that still has its kept folder name is skipped, and Sonarr or Radarr is not asked about it.',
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
    // The rename this task performs is the Servarr call, so `beforeBatch()` asks the media
    // servers alone, and a "Rename in Media Managers" checkbox would be a control that does
    // nothing.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    sharedOptionDescriptions: [
        'ask_connections_to_rescan' => 'The media servers that cover the title are asked to scan its new folder once the media manager has moved it. The media manager is not asked.',
    ],
    notice: [
        'message' => 'Requires a configured Sonarr connection for series or Radarr connection for movies, with the title already managed there. The media manager moves the whole title folder, including files outside the current selection.',
        'type' => 'info',
    ],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
    reportUnit: ReportUnit::Title,
)]
class SyncTitleFolderName extends AbstractBatchProcessor implements RunStartProcessorInterface, RunCompletionProcessorInterface
{
    use StartsRunFromTitles;
    use LeavesFilesInNoTitleFolder;

    public const string OPTION_RENAME_KEPT = 'rename_kept';

    public const string SAVE_WATCH_HISTORY = 'save_watch_history';

    #[SkipReason(when: 'Watch history could not be saved, so no folder is renamed. The cause follows the reason.', blocked: true)]
    private const string NOT_SAVED = 'Watch history could not be saved';

    #[SkipReason(when: '*Set Episode Order in Media Servers*, a .plexmatch task, or a rename to an order works on the series. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'The run is over several series, and the marks of this one could not be read again right before its turn, so its folder keeps its name. The cause follows the reason.', blocked: true)]
    private const string NOT_READ_AGAIN = 'Its watch history could not be read again';

    #[SkipReason(when: 'The folder still has the name you kept on purpose in *Find Renamed Title Folders*, and *Rename Kept Folder Names* is off.')]
    private const string KEPT = 'The folder name is kept on purpose';

    #[SkipReason(when: 'The folder still has the shorter name *Shorten Long Paths for Windows* gave it so that its files fit a Windows path, and *Rename Kept Folder Names* is off.')]
    private const string SHORTENED = '*Shorten Long Paths for Windows* shortened the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder still has the folder name that *Replace Special Characters* or *Shorten Long Titles* gave it in an earlier run, and this run has that option and *Rename Kept Folder Names* off.')]
    private const string GIVEN_BY_OPTION = '{option} gave the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder already has the folder name that *Replace Special Characters* and *Shorten Long Titles* make of the name the media manager suggests.')]
    private const string HAS_OPTION_NAME = 'The folder already has the name the options give it';

    #[SkipReason(when: '*Replace Special Characters* or *Shorten Long Titles* would give two titles of the run the same folder name in one folder, so both keep their own. The details name the other title\'s folder.', blocked: true)]
    private const string SAME_NEW_NAME = 'Another title of this run would get the same folder name';

    #[SkipReason(when: 'No Sonarr or Radarr connection has a root folder over the title, or its kind of title has no folder rename.', blocked: true)]
    private const string NO_MEDIA_MANAGER = 'No media manager owns this title';

    #[SkipReason(when: 'The media manager gives no folder name for the title, as for a kind of title it keeps no folder format for.')]
    private const string NO_FOLDER_FORMAT = '{manager} does not rename this kind of title';

    #[SkipReason(when: 'The title is a copy in another root folder, and the media manager holds its series or movie at the other folder. Its answer follows the reason.', blocked: true)]
    private const string HELD_ELSEWHERE = '{manager} holds this title at another folder';

    #[SkipReason(when: 'The title folder already has the name the media manager\'s folder format gives.')]
    private const string ALREADY_MATCHES = 'The folder already matches {manager}';

    #[SkipReason(when: 'The media manager already records the suggested path for the title, and the folder on disk waits for it to move.')]
    private const string ALREADY_REQUESTED = '{manager} already uses the suggested title path';

    #[SkipReason(when: 'The folder\'s own ID names a live title, and the media manager holds another one, so its suggested name is the other title\'s. The details name both titles and say what to fix or check.', blocked: true)]
    private const string HOLDS_ANOTHER_TITLE = '{manager} holds the wrong title for this folder';

    private readonly BatchLogPresenter $presenter;

    /** The titles of the run that would share a new name, worked out before the first rename while an option changes names. */
    private SharedFolderNames $sharedNames;

    /**
     * What the media manager suggests for each title of the run, by the on-disk key of its folder,
     * read before the first rename while an option changes names, so a title is asked about once.
     *
     * @var array<string, Result<MediaManagerFolderSuggestion>>
     */
    private array $suggestions = [];

    /**
     * The title folder each media manager had not finished renaming when the run stopped waiting for
     * it, by the media manager's name, so the run does not wait as long again for every other title.
     *
     * @var array<string, string>
     */
    private array $unfinished = [];

    /** The row that names the move the media manager is asked for now, or 0 while none is. */
    private int $writtenMove = 0;

    /** The run that keeps the series' watch history, or null when it keeps none. */
    private ?EpisodeRenameRun $run = null;

    /** Why the run's watch history could not be saved, which keeps every folder where it is. */
    private ?string $notSaved = null;

    public function __construct(
        Config                                      $config,
        LoggerInterface                             $logger,
        ResultHandler                               $resultHandler,
        private readonly TitlePathResolver                           $titlePathResolver,
        private readonly MediaManagerPathRouter     $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        BatchLogPresenter                           $presenter,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly MediaTitleFolderChoiceRepository $keeps,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TitleFolderFileUse $fileUse,
        private readonly TitleFolderNameOptions $nameOptions,
        private readonly KeptTitleFolderMove $folderMove,
        private readonly MovedTitleFolder $movedTitleFolder,
        private readonly TaskDeadline $deadline,
        private readonly EpisodeRenameRunFactory $runs,
        private readonly StoppedTitleFolderMoves $writtenMoves,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
        $this->sharedNames = SharedFolderNames::none();
    }

    /**
     * Reads the name of every title of the run before the first folder is renamed, while an option
     * changes names, because two titles that would get the same name both keep their own, and while
     * Keep Watch History is on, because one save before the first rename holds the watch history of
     * every title whose folder gets a new name. A title whose folder keeps its name takes no part.
     */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->sharedNames = SharedFolderNames::none();
        $this->suggestions = [];
        // The task object outlives a run, and Sonarr may have finished since the last one.
        $this->unfinished = [];
        $this->run = null;
        $this->notSaved = null;
        $keepsWatchHistory = Cast::toBool($this->taskRunOptions->get(self::SAVE_WATCH_HISTORY, true), true) && !$this->runOptions->isDryRun();
        if (!$this->nameOptions->any() && !$keepsWatchHistory) {
            return;
        }
        $titlePaths = [];
        foreach ($titles->titles() as $title) {
            if ($title->titlePath !== '') {
                $titlePaths[PathNormalizer::onDiskKey($title->titlePath)] = $title->titlePath;
            }
        }
        $this->logger->info('Reading the folder names that Sonarr and Radarr suggest for ' . CountFormatter::withNoun(count($titlePaths), 'title folder', 'title folders') . ' before the first one is renamed.', LogCategory::forClass(self::class));
        $newPaths = [];
        $read = 0;
        foreach ($titlePaths as $key => $titlePath) {
            if ($this->deadline->stopAsked() || $this->deadline->runLimitReached()) {
                return;
            }
            if ($report !== null) {
                $report(sprintf('Reading the suggested folder name of title %s of %s…', CountFormatter::format(++$read), CountFormatter::format(count($titlePaths))));
            }
            $context = $this->pathContexts->contextFor($titlePath);
            $renamer = $context === null ? null : $this->router->serviceFor($this->folderRenamers, $titlePath, 'suggestTitleFolder');
            if ($context === null || $renamer === null || $this->keptName($titlePath) !== null) {
                continue;
            }
            $suggested = $renamer->suggestTitleFolder($titlePath)->log($this->resultHandler, __METHOD__);
            $this->suggestions[$key] = $suggested;
            $given = $suggested->isSuccess() && !$suggested->getValue()->holdsAnotherTitle() ? $suggested->getValue()->suggestedFolder : null;
            $name = $given === null ? basename($titlePath) : $this->nameOptions->nameFor($given, $suggested->getValue()->managerTitle);
            if ($given !== null && $name !== basename($titlePath)) {
                $newPaths[$titlePath] = PathNormalizer::join(dirname($titlePath), $name);
            }
        }
        if ($this->nameOptions->any()) {
            $this->sharedNames = SharedFolderNames::among($newPaths);
        }
        if ($keepsWatchHistory && $newPaths !== []) {
            $this->keepWatchHistory(array_keys($newPaths));
        }
    }

    /**
     * Saves the watch history of the series whose folders get a new name. A movie keeps its marks,
     * because its server finds it by its IDs, and a save reads the episodes of a series alone.
     *
     * @param list<string> $titlePaths
     */
    private function keepWatchHistory(array $titlePaths): void
    {
        $run = $this->runs->create();
        $begun = $run->beginFolders($titlePaths, SeriesWriters::MATCH_TITLE_FOLDERS)->log($this->resultHandler, __METHOD__);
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

    /** The title folder the run's start reads a file under, for {@see StartsRunFromTitles}. */
    protected function runStartTitleOf(string $file): string
    {
        return $this->titlePathResolver->getTitlePath($file);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $titlePath = '';
        $place = null;
        $itemsForTitle = [];

        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            if ($place === null) {
                $titlePath = $this->titlePathResolver->getTitlePath($taskRunFile->getRealPath());
                $place = TitleFolderPlace::ofTitlePath($this->titlePathResolver, $taskRunFile->getRealPath(), $titlePath);
                $titlePath = $place === TitleFolderPlace::InTitleFolder ? $titlePath : '';
            }

            // The array is built here to stay in step with RenameFilesInMediaManager' filtering.
            $itemsForTitle[] = $taskRunFile;
        }

        if ($itemsForTitle === []) {
            return;
        }
        $noFolder = $place === null ? null : self::noTitleFolder($place);
        if ($noFolder !== null || $titlePath === '') {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport($noFolder ?? TaskSkip::of(self::OUTSIDE_LIBRARIES)));
            return;
        }
        $context = $this->pathContexts->contextFor($titlePath);
        $renamer = $this->router->serviceFor($this->folderRenamers, $titlePath, 'renameTitleDirectory');
        if ($context === null || $renamer === null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_MEDIA_MANAGER)), $titlePath);
            return;
        }
        $source = $context->displayName();

        // The media manager moves the whole folder, so a policy on any file in it decides, and a
        // policy added since the run started does too.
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

        $keep = $this->keptName($titlePath);
        if ($keep !== null) {
            $option = $keep->givenByOptions();
            $this->setOutcomes($batch, ProcessOutcome::unchanged(match (true) {
                $option !== null     => TaskSkip::of(self::GIVEN_BY_OPTION, option: $option),
                $keep->isShortened() => TaskSkip::of(self::SHORTENED),
                default              => TaskSkip::of(self::KEPT),
            }), $titlePath);
            return;
        }

        if ($this->notSaved !== null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_SAVED)->withDetail(FileReportDetail::text($this->notSaved))), $titlePath);
            return;
        }

        // What the options make of the name is worked out first, because a title they leave as it is
        // waits for no file and asks for no move.
        $planned = $this->nameOptions->any() ? $this->planByOptions($renamer, $titlePath, $source) : null;
        if ($planned instanceof ProcessOutcome) {
            $this->setOutcomes($batch, $planned, $titlePath);
            return;
        }

        $unfinished = $this->runOptions->isDryRun() ? null : ($this->unfinished[$source] ?? null);
        if ($unfinished !== null) {
            $this->setOutcomes($batch, $planned === null && $this->alreadyMatches($renamer, $titlePath)
                ? ProcessOutcome::unchanged(TaskSkip::of(self::ALREADY_MATCHES, manager: $source))
                : ProcessOutcome::deferred(FileUseCause::Other, reason: sprintf('%s had not finished the rename of "%s", an earlier title folder of this run, so this one was not asked for. Retry it once %s has finished.', $source, $unfinished, $source))
                    ->withReport(FileReport::summary('Deferred: ' . $source . ' has not finished an earlier rename')), $titlePath);
            return;
        }

        // The media manager moves every file of the folder, the files outside the run's selection
        // included, so the run holds each of them until the move is done, and waits for one another
        // run is changing. A title whose folder keeps its name waits for nothing.
        $filesBelow = static fn(): array => MovedAlong::filesBelow($titlePath);
        $claimed = $this->claimFolder($titlePath, $filesBelow, false);
        if ($claimed->isSuccess() && !$claimed->getValue()->isHeld()) {
            if ($planned === null && $this->alreadyMatches($renamer, $titlePath)) {
                $this->setOutcomes($batch, ProcessOutcome::unchanged(TaskSkip::of(self::ALREADY_MATCHES, manager: $source)), $titlePath);
                return;
            }
            $claimed = $this->claimFolder($titlePath, $filesBelow);
        }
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
            $this->askForRename($batch, $renamer, $titlePath, $itemsForTitle, $source, $planned);
        } finally {
            // A move the library followed took its row away, so a row left here names one that did not end.
            $this->endWrittenMove(false);
            $this->releaseFolder($claim);
        }
    }

    /**
     * Writes the move down right before the media manager is asked for it, so the folder of a run that is
     * stopped before the library follows it is followed by the background runner, see {@see StoppedTitleFolderMoves}.
     */
    private function writeMoveDown(string $titlePath, string $newTitlePath): void
    {
        $this->writtenMove = $this->writtenMoves->begin($titlePath, $newTitlePath);
    }

    /** Ends the row of the move, which goes once the library has the new folder, and otherwise waits for the background runner. */
    private function endWrittenMove(bool $isFollowed): void
    {
        $written = $this->writtenMove;
        $this->writtenMove = 0;
        $this->writtenMoves->end($written, $isFollowed);
    }

    /**
     * Whether the folder already has the name the media manager suggests for it. Only a title the
     * options do not rename is asked about, because one they do rename can have that name already.
     */
    private function alreadyMatches(MediaManagerFolderRenamer $renamer, string $titlePath): bool
    {
        $suggested = $this->suggestionFor($renamer, $titlePath);
        $suggestion = $suggested->isSuccess() ? $suggested->getValue() : null;

        return $suggestion !== null && !$suggestion->holdsAnotherTitle() && $suggestion->suggestedFolder === $suggestion->currentFolder;
    }

    /** @return Result<MediaManagerFolderSuggestion> What the media manager suggests for the title, asked once while an option changes names. */
    private function suggestionFor(MediaManagerFolderRenamer $renamer, string $titlePath): Result
    {
        return $this->suggestions[PathNormalizer::onDiskKey($titlePath)] ?? $renamer->suggestTitleFolder($titlePath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Asks the media manager to rename the folder the run holds, and waits until it has moved it and
     * the library follows it.
     *
     * @param list<TaskRunFile> $itemsForTitle
     * @param ?array{name: string, reason: string} $planned The name the options give the folder and the reason it is kept for, or null when the media manager's own name is asked for.
     */
    private function askForRename(BatchContext $batch, MediaManagerFolderRenamer $renamer, string $titlePath, array $itemsForTitle, string $source, ?array $planned): void
    {
        // Each file is checked for use by another program before the media manager is asked, and
        // one in use defers the title.
        if ($this->runOptions->isCheckFileUse()) {
            $inUse = $this->fileUse->firstInUse($titlePath);
            if ($inUse !== null) {
                $this->logger->info('Deferred the title folder ' . LogText::path($titlePath) . ': ' . TitleFolderFileUse::sentence($inUse['path'], $inUse['verdict']), LogCategory::forClass(self::class));
                $this->setOutcomes($batch, TitleFolderFileUse::deferral($inUse['path'], $inUse['verdict']), $titlePath);
                return;
            }
        }

        $this->logger->debug('beforeBatch: titlePath=' . LogText::path($titlePath) . ' files=' . count($itemsForTitle), LogCategory::forClass(self::class));

        $this->presenter->setShowItemPath(false);

        if ($planned !== null) {
            $this->renameByOptions($batch, $titlePath, $source, $planned['name'], $planned['reason']);
            return;
        }

        $renamed = $renamer->renameTitleFolder($titlePath, $itemsForTitle, fn(string $newTitlePath) => $this->writeMoveDown($titlePath, $newTitlePath))
            ->log($this->resultHandler, __METHOD__);

        if ($renamed->isFailure()) {
            $this->presenter->setShowItemPath(true);
            $failure = Result::commandFailure("The media manager did not rename the title folder\n" . $source)->withCause($renamed);
            $failure->log($this->resultHandler, __METHOD__);
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::failure($failure)), $titlePath);
            return;
        }

        if ($renamed->isNoOp()) {
            $this->setOutcomes($batch, self::heldElsewhere($source, $renamed->getMessage()), $titlePath);
            return;
        }

        $rename = $renamed->getValue();
        if ($rename->state === MediaManagerFolderRenameState::HoldsAnotherTitle && $rename->suggestion !== null) {
            $this->setOutcomes($batch, self::holdsAnotherTitle($source, $rename->suggestion), $titlePath);
            return;
        }
        if ($rename->targetFolder === null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FOLDER_FORMAT, manager: $source)), $titlePath);
            return;
        }
        if ($rename->state === MediaManagerFolderRenameState::AlreadyMatches) {
            $this->setOutcomes($batch, ProcessOutcome::unchanged(TaskSkip::of(self::ALREADY_MATCHES, manager: $source)), $titlePath);
            return;
        }
        if ($rename->state === MediaManagerFolderRenameState::AlreadyRequested) {
            $this->setOutcomes($batch, ProcessOutcome::unchanged(TaskSkip::of(self::ALREADY_REQUESTED, manager: $source)), $titlePath);
            return;
        }
        if ($this->runOptions->isDryRun()) {
            $this->setOutcomes($batch, ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would ask ' . $source . ' to rename the title folder')), $titlePath, $rename->targetFolder);
            return;
        }
        $report = FileReport::summary('Asked ' . $source . ' to rename the title folder to ' . $rename->targetFolder);
        $asks = $this->runOptions->isAskConnectionsToRescan();
        $moved = $this->movedTitleFolder->settle($renamer, $rename, $titlePath, $rename->newTitlePath, $asks, $this->run)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            if ($moved->isRuntimeFailure()) {
                $this->unfinished[$source] = basename($titlePath);
            }
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(
                FileReport::summary($source . ' did not finish the rename of the title folder')->withDetail(FileReportDetail::text($moved->getMessage())),
            ), $titlePath);
            return;
        }
        // getStatus() rather than isNoOp(): the isFailure() guard above narrows the Result past a
        // no-op for PHPStan.
        $this->endWrittenMove($moved->getStatus() === ResultStatus::Success && $moved->getValue() !== false);
        if ($moved->getStatus() === ResultStatus::NoOp) {
            $report = $report->withDetail(FileReportDetail::text(($asks ? 'The media servers were not asked to scan the new folder. ' : '') . $moved->getMessage()));
        }
        $this->setOutcomes($batch, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTitlePathUpdated($rename->targetFolder))
            ->report($report)
            ->build(), $titlePath, $rename->targetFolder);
    }

    /**
     * The name the options make of the one the media manager suggests, with the reason it is kept
     * for, the title's outcome when its folder is not renamed, or null when the options change
     * nothing in this title's name, so the media manager renames it as it does without them.
     *
     * The name is kept on purpose with the option that gave it, also when the folder has it
     * already, so a later run that has the option off does not give the suggested name back.
     *
     * @return ProcessOutcome|array{name: string, reason: string}|null
     */
    private function planByOptions(MediaManagerFolderRenamer $renamer, string $titlePath, string $source): ProcessOutcome|array|null
    {
        $suggested = $this->suggestionFor($renamer, $titlePath);
        if ($suggested->isNoOp() && $suggested->getFailureReason() === MediaManagerNoItemReason::HeldAtAnotherFolder) {
            return self::heldElsewhere($source, $suggested->getMessage());
        }
        if (!$suggested->isSuccess()) {
            $this->presenter->setShowItemPath(true);
            $failure = Result::commandFailure("The media manager did not rename the title folder\n" . $source)->withCause($suggested);
            $failure->log($this->resultHandler, __METHOD__);

            return ProcessOutcome::failed()->withReport(FileReport::failure($failure));
        }
        $suggestion = $suggested->getValue();
        if (!$suggestion->supported) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FOLDER_FORMAT, manager: $source));
        }
        if ($suggestion->holdsAnotherTitle()) {
            return self::holdsAnotherTitle($source, $suggestion);
        }
        $given = $suggestion->suggestedFolder;
        if ($given === null) {
            return null;
        }
        $name = $this->nameOptions->nameFor($given, $suggestion->managerTitle);
        $other = $this->sharedNames->otherThan($titlePath);
        if ($other !== null) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::SAME_NEW_NAME)
                ->withDetail(FileReportDetail::text(sprintf('This folder and the folder %s would both be named %s.', $other, $name))));
        }
        $reason = $this->nameOptions->reasonFor($given, $suggestion->managerTitle);
        $dryRun = $this->runOptions->isDryRun();
        if ($reason === '') {
            $this->forgetOptionName($titlePath, $name, $dryRun);

            return null;
        }
        if ($name === basename($titlePath)) {
            if (!$dryRun) {
                $managerId = $suggestion->managerId === '' ? '' : $suggestion->idType . '-' . $suggestion->managerId;
                $this->keeps->keepGivenName($titlePath, $name, $managerId, $reason, DbClock::now())->log($this->resultHandler, __METHOD__);
            }

            return ProcessOutcome::unchanged(TaskSkip::of(self::HAS_OPTION_NAME));
        }

        return ['name' => $name, 'reason' => $reason];
    }

    /** Has the media manager give the folder the run holds the name the options made, and keeps that name on purpose for `$reason`. */
    private function renameByOptions(BatchContext $batch, string $titlePath, string $source, string $name, string $reason): void
    {
        $dryRun = $this->runOptions->isDryRun();
        $moved = $this->folderMove->move($titlePath, $name, $reason, $source, $dryRun, $this->runOptions->isAskConnectionsToRescan(), $this->run, fn(string $newTitlePath) => $this->writeMoveDown($titlePath, $newTitlePath));
        $this->endWrittenMove(!$moved->keepsName() && $moved->isFollowed);
        if ($moved->isUnfinished) {
            $this->unfinished[$source] = basename($titlePath);
        }
        if ($moved->keepsName()) {
            $this->presenter->setShowItemPath(true);
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::summary('The title folder was not renamed')
                ->withDetail(FileReportDetail::text('The title folder keeps its name, because ' . rtrim($moved->keptReason, '.') . '.'))), $titlePath);
            return;
        }
        if ($dryRun) {
            $this->setOutcomes($batch, ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would ask ' . $source . ' to rename the title folder')), $titlePath, $name);
            return;
        }
        $this->setOutcomes($batch, new ProcessOutcomeBuilder()
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTitlePathUpdated($name))
            ->report(FileReport::summary('Asked ' . $source . ' to rename the title folder to ' . $name))
            ->build(), $titlePath, $name);
    }

    /**
     * Takes the mark of an option off a folder whose name the options no longer change, in a real
     * run, so the folder follows the media manager's name from then on.
     */
    private function forgetOptionName(string $titlePath, string $name, bool $dryRun): void
    {
        if ($dryRun || $name !== basename($titlePath)) {
            return;
        }
        $found = $this->keeps->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
        $keep = $found->isSuccess() ? $found->getValue() : null;
        if ($keep !== null && $keep->givenByOptions() !== null) {
            $this->keeps->forgetGivenName($titlePath, $name, $keep->reason)->log($this->resultHandler, __METHOD__);
        }
    }

    private static function heldElsewhere(string $source, string $answer): ProcessOutcome
    {
        return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::HELD_ELSEWHERE, manager: $source)->withDetail(FileReportDetail::output($answer)));
    }

    private static function holdsAnotherTitle(string $source, MediaManagerFolderSuggestion $suggestion): ProcessOutcome
    {
        return ProcessOutcome::skipped()->withReport(
            TaskSkip::of(self::HOLDS_ANOTHER_TITLE, manager: $source)
                ->withDetail(FileReportDetail::text(WrongTitleHeldNotice::summary($suggestion, $source)))
                ->withDetail(FileReportDetail::text(WrongTitleHeldNotice::fix($suggestion, $source))),
        );
    }

    /**
     * The title's row carries the outcome of the one request, named by the title folder, with the
     * folder's new name when it is renamed, and each file of the title carries the same outcome. A
     * rename moves every file with its folder, so each file says so and keeps the change in its own
     * history, and the folder's history shows the run's changes to its files as one.
     */
    private function setOutcomes(BatchContext $batch, ProcessOutcome $outcome, string $titlePath = '', ?string $newFolder = null): void
    {
        $files = $batch->getTaskRunFiles();
        if ($files === []) {
            return;
        }
        $report = $outcome->report;
        if ($report !== null) {
            $unitReport = $titlePath !== '' ? $report->withSubject(basename($titlePath)) : $report;
            if ($newFolder !== null) {
                $unitReport = $unitReport->withDetail(FileReportDetail::tags(RenameReport::NEW_NAME, [['text' => $newFolder]], FileReportTagTone::Changed));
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

    /**
     * The mark of a folder that still has a name kept on purpose, which the run leaves alone, or
     * null when the run renames the folder, because it renames kept names or has on every option
     * that gave the name, which then works the name out again.
     */
    private function keptName(string $titlePath): ?MediaTitleFolderChoice
    {
        if (Cast::toBool($this->taskRunOptions->get(self::OPTION_RENAME_KEPT, false), false)) {
            return null;
        }
        $found = $this->keeps->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
        $keep = $found->isSuccess() ? $found->getValue() : null;

        return $keep !== null && $keep->folderName === basename($titlePath) && !$this->nameOptions->workOutAgain($keep) ? $keep : null;
    }
}
