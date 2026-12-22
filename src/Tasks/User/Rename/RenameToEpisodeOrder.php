<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Rename\SidecarMove;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerTitleListings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameNfoFiles;
use App\MetadataProvider\EpisodeRename\EpisodeRenameOrders;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\EpisodeRename\SeriesRenameStop;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\KeepsItsOwnUndoListInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\RingTurn;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\RingStop;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Manage\MovedAlong;

/**
 * Gives the files of whole series the numbers of an episode order of the provider Tabularr numbers
 * each series by, TMDB or TVDB, with their sidecars and the folders of their own, and moves them
 * between the series' season folders.
 *
 * {@see EpisodeRenamePlanner} decides what each file is called. The task renames in the plan's
 * order, so every new name is free when its turn comes, and never over a file. Each file is at its
 * old name or its new one at every moment, whatever ends the run. {@see EpisodeRenameRun} carries
 * watch history and a person's answers along. See docs/METADATA_PROVIDERS.md "Renaming to an
 * order".
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : '3b3ffe32',
    label        : 'Rename Files to Episode Order',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    renamesOnly  : true,
    description  : 'A series\' files take the season and episode numbers of an order of the provider Tabularr numbers the series by, TMDB or TVDB.',
    experimental : 'The task renames only the series Sonarr does not manage, because Sonarr cannot yet be told to use another episode order and would rename the files back to TVDB\'s numbers.',
    changeVerb   : 'renamed',
    icon         : 'fa-arrow-down-short-wide',
    category     : 'rename',
    defaults     : [
        'include_extensions'                    => ['@video'],
        'skip_processed'                  => false,
        self::ORDER                       => EpisodeRenameOrders::EACH_SERIES,
        self::SEASON_FOLDERS              => self::SEASON_FOLDERS_DEFAULT,
        self::IN_PART                     => self::IN_PART_DEFAULT,
        self::SAVE_WATCH_HISTORY          => true,
        LongNamesTaskOption::KEY          => LongNamesTaskOption::APP_SETTING,
        self::CHOSEN_PARTS                => '',
    ],
    optionsSchema: [
        [
            'key'         => self::ORDER,
            'type'        => 'select',
            'label'       => 'Episode Order',
            'description' => 'Files are numbered by this order. The default is each series\' own choice.',
            'options'     => [
                ['value' => EpisodeRenameOrders::EACH_SERIES, 'label' => 'Each Series\' Choice'],
                ['value' => 'aired', 'label' => 'Aired'],
                ['value' => 'dvd', 'label' => 'DVD'],
                ['value' => 'absolute', 'label' => 'Absolute'],
            ],
        ],
        [
            'key'         => self::SEASON_FOLDERS,
            'type'        => 'checkbox',
            'label'       => 'Move to Season Folders',
            'description' => 'A file whose season changes is also moved into that season\'s folder, where Sonarr and Plex look for it. When this is off, the file is renamed in the folder it is in.',
            'folded'      => true,
        ],
        [
            'key'         => self::IN_PART,
            'type'        => 'checkbox',
            'label'       => 'Allow Partial Renames',
            'description' => 'When the order does not hold some of a series\' files, the other files of the series are renamed. When this is off, the whole series is skipped.',
        ],
        [
            'key'         => self::SAVE_WATCH_HISTORY,
            'type'        => 'checkbox',
            'label'       => 'Keep Watch History',
            'description' => 'Watched state, counts, and positions are kept and put back after the rename.',
            'help'        => ['topic' => 'subject:rename-keeps-watch-history', 'label' => 'Why keep watch history?'],
        ],
        LongNamesTaskOption::FIELD,
        [
            'key'         => self::CHOSEN_PARTS,
            'type'        => 'text',
            'label'       => 'Chosen Parts',
            'description' => 'Files a person chose for one episode are named as its parts, part1 and part2, rather than stopping the series. ' . NameMark::OPEN . 'Reorder Files' . NameMark::CLOSE . ' fills it in, and empty means an ordinary run.',
            'showInTaskPicker' => false,
            TaskPresetOptionsValidator::OF_ONE_RUN => true,
        ],
    ],
    offersUndo : true,
    mutatesFiles : true,
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    leavesDiscTreesWhole: true,
    targetNotices: true,
    searchTerms: ['DVD order', 'absolute order', 'renumber'],
)]
class RenameToEpisodeOrder extends AbstractBatchProcessor implements KeepsItsOwnUndoListInterface, CarriesSidecarsInterface, RunStartProcessorInterface, RunCompletionProcessorInterface, ClosingNoteInterface
{
    use StartsRunFromTitles;
    use SkipsSearchMatchedTitles;

    public const string ORDER = 'episode_order';
    public const string SEASON_FOLDERS = 'season_folders';
    public const string IN_PART = 'in_part';

    /** Whether a file whose season changes moves to that season's folder, unless the run says otherwise. */
    public const bool SEASON_FOLDERS_DEFAULT = true;

    /** Whether a series is renamed without the files that stop it, unless the run says otherwise. */
    public const bool IN_PART_DEFAULT = false;
    public const string SAVE_WATCH_HISTORY = 'save_watch_history';

    /** The groups of files Reorder Files chose as the parts of one episode, see {@see ChosenEpisodes}. */
    public const string CHOSEN_PARTS = 'chosen_parts';

    #[SkipReason(when: 'The file is no episode of a series in the library, as a movie, an extra, or a file no library scan has found.')]
    private const string NO_EPISODE = 'The file is not a numbered episode';

    #[SkipReason(when: 'Sonarr manages the series and names its files by TVDB\'s episode numbers, so it would rename them back to those numbers.', blocked: true)]
    private const string NAMED_BY = '{manager} manages this series and would rename its files back';

    #[SkipReason(when: 'Sonarr serves the series\' folder and did not answer when the task asked whether it still manages the series, so the task cannot know whether Sonarr would rename the files back.', blocked: true)]
    private const string UNANSWERED = '{manager} did not answer, so Tabularr cannot tell whether it still manages this series';

    #[SkipReason(when: 'The series has no match on the provider Tabularr numbers it by, or the order was not fetched for it. What is missing follows the reason.', blocked: true)]
    private const string NO_ORDER = 'The series has no such order';

    #[SkipReason(when: 'The order does not list the episode of one of the series\' files, or a file has no match or Tabularr is not sure which episode it holds. *Allow Partial Renames* renames the others.', blocked: true)]
    private const string ORDER_LACKS = 'The order does not hold {files}';

    #[SkipReason(when: 'A file of the series holds two or more episodes that are not next to each other in the order, which no name can say.', blocked: true)]
    private const string APART = 'A file\'s episodes are not next to each other in the order';

    #[SkipReason(when: 'Two files of the series would take one number, as when the provider lists their episodes as one.', blocked: true)]
    private const string SAME_NUMBER = 'Two files would both be {number}';

    #[SkipReason(when: 'The name of a file of the series holds no season and episode number in a spelling the task can write over, such as `S01E02`.', blocked: true)]
    private const string NO_NUMBER = 'A name holds no number that can be changed';

    #[SkipReason(when: 'A file of the series is in a folder of its own below the season folder, and the folder is named after the episode.', blocked: true)]
    private const string FOLDER_NUMBER = 'A folder is named after an episode';

    #[SkipReason(when: 'A new name is longer than the folder allows, and *Long Name Handling* is set to refuse it or its title cannot be cut short enough. The limit follows the reason.', blocked: true)]
    private const string TOO_LONG = 'A new name is too long';

    #[SkipReason(when: 'A file that is not part of the series\' rename already has one of the new names.', blocked: true)]
    private const string NAME_TAKEN = 'A file with the new name already exists';

    #[SkipReason(when: '*Allow Partial Renames* is on, and another file of the series has the new number or file name and keeps it. Why that file is not renamed follows the reason.', blocked: true)]
    private const string PLACE_KEPT = 'It would take the place of {file}, which is not renamed';

    #[SkipReason(when: 'Files of the series would trade file names, as when each of two files gets the file name of the other, and one of them cannot be renamed. Every one of them keeps its file name then. Why that file cannot be renamed follows the reason.', blocked: true)]
    private const string TRADE_STOPPED = 'It would trade file names with {file}, which cannot be renamed';

    #[SkipReason(when: 'The file would trade file names with other files of the series, and something that began after the run did keeps it from being renamed: a safety policy that protects it, a library that is read only now, or another run that works on it. Which one it is follows the reason.', blocked: true)]
    private const string NOT_RENAMED = 'It cannot be renamed now';

    #[SkipReason(when: 'The disk or the folder stopped taking changes while files traded file names, so one of them waits in a hidden folder beside the others. Tabularr gives it its file name back by itself. Why it waits follows the reason.', blocked: true)]
    private const string TRADE_UNFINISHED = 'A file it trades file names with could not be given its file name yet';

    #[SkipReason(when: 'Files that trade file names are in folders on two drives, and a folder beside one of them, such as a `.trickplay` folder, cannot be renamed into a folder on another drive.', blocked: true)]
    private const string FOLDER_ON_ANOTHER_DRIVE = 'The folder {folder} would have to go to another drive';

    #[SkipReason(when: 'The run holds a part of the series, or leaves out a file that is in use, protected, or excluded by a filter.', blocked: true)]
    private const string NOT_IN_RUN = 'The run does not hold every file of the series';

    #[SkipReason(when: '*Allow Partial Renames* is on, and the file is one the order does not place.', blocked: true)]
    private const string LEFT = 'The order gives the file no number';

    #[SkipReason(when: 'A special the order does not hold keeps its name, and the rest of the series is renamed.')]
    private const string KEPT_SPECIAL = 'The order does not hold this special';

    #[SkipReason(when: 'The file already has the number the order gives it.')]
    private const string SAME = 'The file already has its number in the order';

    #[SkipReason(when: 'A file that has the new number or name could not be renamed first, so this one keeps its name.', blocked: true)]
    private const string WAITS = 'Another file still has the new number';

    #[SkipReason(when: 'Watch history could not be saved, so nothing is renamed. The cause follows the reason.', blocked: true)]
    private const string NOT_SAVED = 'Watch history could not be saved';

    #[SkipReason(when: 'A sidecar that moves with the file, such as a subtitle or a `.trickplay` folder, would take a name another one already has.', blocked: true)]
    private const string SIDECAR_TAKEN = 'The sidecar name {name} is taken';

    #[SkipReason(when: 'A subtitle, a `.trickplay` folder, or another sidecar of no file of this name is at the new name, as one that could not move with its own video. It would become this file\'s.', blocked: true)]
    private const string SIDECAR_WAITS = 'Another file\'s {name} is at the new name';

    #[SkipReason(when: '*Set Episode Order in Media Servers*, a .plexmatch task, or another rename to an order works on the series. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'The run is over several series, and the marks of this one could not be read again right before its turn, so it is left as it is. The cause follows the reason.', blocked: true)]
    private const string NOT_READ_AGAIN = 'Its watch history could not be read again';

    #[SkipReason(when: 'The files or the title folder of the series moved or changed after the run began, so what the run planned and saved for the series no longer fits it. A new run takes the series as it is now.', blocked: true)]
    private const string CHANGED = 'The series changed after the run began';

    #[SkipReason(when: 'The library could not be read, so no file of the series is renamed.', blocked: true)]
    private const string NOT_READ = 'The series could not be read';

    private ?EpisodeRenameRun $run = null;

    /** Why the run renames nothing, or null when it may. */
    private ?string $notReady = null;

    private ?SeriesRenamePlan $plan = null;

    /** @var array<string, EpisodeRenameFile> The files of the series it renamed, or would. */
    private array $done = [];

    /** @var array<string, Result<ProcessOutcome>> What became of each file that traded names, by the path it had. */
    private array $traded = [];

    /** @var array<string, RingStop> What keeps files from trading names, by the path of each of them. */
    private array $stoppedRings = [];

    /** @var array<string, true> The paths files of the series came to in this run, so nothing there is taken for a file that was there before. */
    private array $arrived = [];

    /** @var array<string, true> The folders the series' files left. */
    private array $left = [];

    /**
     * The names a dry run's renames of the series would free, by path, with true, and the names
     * they would take, with false. A dry run moves nothing, so it reads these before the disk.
     *
     * @var array<string, bool>
     */
    private array $dryNames = [];

    /** @var array<string, true> */
    private array $heldKeys = [];

    private int $renumbered = 0;

    /** Why the series is left as it is, once its first file's turn came. */
    private ?TaskSkip $refused = null;

    /** @var array<string, true> The files of the series whose name and place in their folder another video shared when it began. */
    private array $shared = [];

    /** @var array{places: array<string, string>, foreign: bool} What the app's `.plexmatch` said of the series before. */
    private array $plexmatch = ['places' => [], 'foreign' => false];

    /** @var list<string> The series whose `.plexmatch` is not the app's, by name. */
    private array $foreign = [];

    /** @var array<int, Result<bool>> Whether the media manager serving each series' folder holds it now, by title, asked once a run. */
    private array $held = [];

    /** The NFO files that moved with their videos, or would. */
    private int $nfoFiles = 0;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly EpisodeRenamePlanner $planner,
        private readonly EpisodeRenameRepository $repository,
        private readonly EpisodeRenameRunFactory $runs,
        private readonly FileTransfer $fileTransfer,
        private readonly SidecarFiles $sidecarFiles,
        private readonly FollowingSidecars $followingSidecars,
        private readonly PlexmatchNumbers $plexmatchNumbers,
        private readonly MediaManagerPathContexts $managers,
        private readonly MediaManagerTitleListings $listings,
        private readonly JoinAfterRename $joins,
        private readonly RecordedTrades $trades,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Plans every series before the first is renamed, so one save of watch history holds them all.
     * Each series is planned with the run's files of every title folder that holds a file of it, so
     * a series whose files lie in two folders, as for a moment while a title folder's move merges,
     * is planned with all of them.
     */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->run = null;
        $this->held = [];
        $this->notReady = null;
        $this->renumbered = 0;
        $this->nfoFiles = 0;
        $this->foreign = [];
        if ($this->runOptions->isDryRun()) {
            return;
        }
        $foldersOf = [];
        foreach ($titles->titles() as $title) {
            $ids = $this->repository->titleIdsOf($titles->filesOf([$title->titlePath]))->log($this->resultHandler, __METHOD__);
            if ($ids->isFailure()) {
                $this->notReady = ReaderMessage::of($ids);
                return;
            }
            foreach ($ids->getValue() as $titleId) {
                $foldersOf[$titleId][] = $title->titlePath;
            }
        }
        $titlePaths = [];
        foreach ($foldersOf as $titleId => $folders) {
            $plan = $this->planOf($titleId, array_fill_keys($titles->filesOf($folders), true));
            if ($plan !== null && $plan->moves !== []) {
                $titlePaths[] = $plan->titlePath;
            }
        }
        if ($titlePaths === []) {
            return;
        }
        $run = $this->runs->create();
        $begun = $run->begin($titlePaths, Cast::toBool($this->taskRunOptions->get(self::SAVE_WATCH_HISTORY, true)), SeriesWriters::RENAME)->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure()) {
            $this->notReady = ReaderMessage::of($begun);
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

    /** Asks the media servers and leaves what is owed to the task that puts watch history back. */
    #[\Override]
    public function afterRun(): void
    {
        $this->run?->finish($this->runOptions->isAskConnectionsToRescan());
        $this->run = null;
    }

    #[\Override]
    public function closingNote(): string
    {
        $sentences = [];
        if ($this->nfoFiles > 0) {
            $sentences[] = $this->nfoNote();
        }
        if ($this->foreign !== []) {
            $sentences[] = self::plexmatchNote($this->foreign);
        }

        return implode(' ', $sentences);
    }

    /**
     * The sentence about the series whose `.plexmatch` file Tabularr did not write, which names at
     * most three of them and counts the rest, because Run Info lists each one.
     *
     * @param list<string> $foreign The series, by name.
     */
    public static function plexmatchNote(array $foreign): string
    {
        $count = count($foreign);
        if ($count > ListWords::LISTED) {
            return sprintf(
                NameMark::fromStars('The .plexmatch files of %s series, such as %s, were not written by Tabularr and stay as they are; *Run Info* lists each one.'),
                CountFormatter::format($count),
                ListWords::joined(array_slice($foreign, 0, ListWords::LISTED)),
            );
        }

        return 'The .plexmatch of ' . ListWords::joined($foreign) . ($count === 1 ? ' was not written by Tabularr and stays as it is.' : ' were not written by Tabularr and stay as they are.');
    }

    private function nfoNote(): string
    {
        $one = $this->nfoFiles === 1;

        return CountFormatter::withNoun($this->nfoFiles, 'NFO file', 'NFO files')
            . ($this->runOptions->isDryRun() ? ' would move along and keep ' : ($one ? ' moved along and keeps ' : ' moved along and keep '))
            . ($one ? 'its old number. A media server that reads NFO files goes by it.' : 'their old numbers. A media server that reads NFO files goes by them.');
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->plan = null;
        $this->done = [];
        $this->left = [];
        $this->traded = [];
        $this->stoppedRings = [];
        $this->arrived = [];
        $this->dryNames = [];
        $this->refused = null;
        $this->shared = [];
        $files = $batch->getTaskRunFiles();
        $paths = array_values(array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $files));
        $titles = $this->repository->titleIdsOf($paths)->log($this->resultHandler, __METHOD__);
        $titleId = $titles->isSuccess() ? $titles->getValue()[0] ?? 0 : 0;
        if ($titleId === 0) {
            return;
        }
        $this->plan = $this->planOf($titleId, array_fill_keys($paths, true));
        if ($this->plan === null) {
            return;
        }
        $this->heldKeys = SidecarFiles::heldKeys($this->plan->moves);
        $turns = array_flip($this->plan->moves);
        usort($files, static fn(TaskRunFile $a, TaskRunFile $b): int => ($turns[$a->getRealPath()] ?? PHP_INT_MAX) <=> ($turns[$b->getRealPath()] ?? PHP_INT_MAX));
        $batch->setTaskRunFiles($files);
        $this->shared = self::sharing($this->plan);
        $this->plexmatch = $this->plexmatchNumbers->of($this->plan->titlePath);
        if ($this->plexmatch['foreign'] && $this->plan->moves !== []) {
            $this->foreign[] = $this->plan->title;
        }
        $this->recordSeries($this->plan);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $plan = $this->plan;
        if ($plan === null) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_READ));
        }
        // The plan stops a series whose only match is a search match nobody confirmed, because its
        // order and episode titles must not reach a file name. The Episode Matching card reads the
        // same stop, so it never offers a rename this refuses. See SearchMatchHold.
        if ($plan->stop !== null && $plan->stop->heldBy !== []) {
            return ItemResult::skipped($this->searchMatchSkipFor(SearchMatchHolds::namesText($plan->stop->heldBy)));
        }
        if ($plan->stop !== null && $plan->stop->state === null) {
            return ItemResult::skipped(match (true) {
                $plan->stop->unanswered => TaskSkip::of(self::UNANSWERED, manager: $plan->stop->who),
                $plan->stop->who !== '' => TaskSkip::of(self::NAMED_BY, manager: $plan->stop->who),
                default                 => TaskSkip::of(self::NO_ORDER)->withDetail(FileReportDetail::text($plan->stop->reason)),
            });
        }
        $file = $plan->file($path);
        if ($file === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_EPISODE));
        }
        if ($plan->stop !== null) {
            return ItemResult::skipped($this->stopped($plan));
        }
        if ($file->state === EpisodeRenameState::Same) {
            return ItemResult::unchanged(TaskSkip::of(self::SAME));
        }
        if ($file->state === EpisodeRenameState::KeptSpecial) {
            return ItemResult::unchanged(TaskSkip::of(self::KEPT_SPECIAL));
        }
        if ($file->state !== EpisodeRenameState::Rename) {
            return ItemResult::skipped($this->left($file));
        }

        return $this->rename($taskRunFile, $file, $plan);
    }

    /** A run that is ended in the middle of a series leaves no renamed file the library does not know of. */
    #[\Override]
    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        if ($batch->getOutcome($taskRunFile)->changed ?? false) {
            $batch->reconcileItem($taskRunFile);
        }
    }

    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        $plan = $this->plan;
        if ($plan === null) {
            return;
        }
        $this->recordSeries($plan);
        if (!$this->runOptions->isDryRun()) {
            $this->fileTransfer->removeCreatedFolders(array_map(strval(...), array_keys($this->left)));
            $this->queueJoins($plan);
        }
    }

    /**
     * Queues Join Video Parts on part 1 of each group of parts a person chose to join in Reorder
     * Files, once this run has named the group's files as parts, so the join finds them. A group the
     * run left unnamed, as when the series stopped, queues no join, and the task log says so.
     */
    private function queueJoins(SeriesRenamePlan $plan): void
    {
        $chosen = ChosenEpisodes::fromText(Cast::toString($this->taskRunOptions->get(self::CHOSEN_PARTS, '')));
        if (!$chosen->join || $chosen->parts === []) {
            return;
        }
        $named = [];
        foreach ($chosen->parts as $group) {
            $first = array_find($plan->files, static fn(EpisodeRenameFile $file): bool => $file->mediaFileId === $group[0]);
            $isPart = $first !== null && $first->part === 1 && ($first->state === EpisodeRenameState::Same || isset($this->done[$first->path]));
            if ($isPart) {
                $named[] = $group[0];
            } else {
                $this->logger->warning(NameMark::fromStars('*Join Video Parts* was not queued for a group of parts, because they were not named as parts.'), LogCategory::forClass(self::class));
            }
        }
        $queued = $this->joins->queue($named)->log($this->resultHandler, __METHOD__);
        if ($named !== [] && $queued->isSuccess()) {
            $this->logger->info(NameMark::fromStars('*Join Video Parts* is queued to join the parts.'), LogCategory::forClass(self::class));
        }
    }

    /** @return Result<ProcessOutcome> */
    private function rename(TaskRunFile $taskRunFile, EpisodeRenameFile $file, SeriesRenamePlan $plan): Result
    {
        $dryRun = $this->runOptions->isDryRun();
        if ($this->notReady !== null) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_SAVED)->withDetail(FileReportDetail::text($this->notReady)));
        }
        $refused = $dryRun ? null : $this->turnRefusal($plan);
        if ($refused !== null) {
            return ItemResult::skipped($refused);
        }
        // The file waits until every file whose name or number it takes was renamed. A file the batch
        // engine ended without asking the task, as when a step threw, was not renamed either.
        if (array_any($plan->after[$file->path] ?? [], fn(string $other): bool => !isset($this->done[$other]))) {
            return ItemResult::skipped(TaskSkip::of(self::WAITS));
        }
        $ring = $plan->ringOf($file->path);
        if ($ring !== []) {
            return $this->trade($taskRunFile, $plan, $ring);
        }
        $planned = $this->sidecarFiles->planTo($file->path, $file->newPath, $this->heldKeys)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not plan the sidecar names')->withCause($planned);
        }
        $sidecars = [...$planned->getValue(), ...$this->sidecarFiles->folderMoves($file->path, $file->newPath, isset($this->shared[$file->path]))];
        $taken = array_find($sidecars, fn(SidecarMove $move): bool => $dryRun ? $this->isTakenInADryRun($move) : $this->sidecarFiles->isTaken($move));
        if ($taken !== null) {
            return ItemResult::skipped(TaskSkip::of(self::SIDECAR_TAKEN, name: basename($taken->newPath)));
        }
        if ($dryRun) {
            $this->noteDry([new SidecarMove($file->path, $file->newPath), ...$sidecars]);

            return $this->wouldRename($file, $sidecars);
        }
        // The sidecars move with the file, so the claim holds them too.
        $claim = $this->claimFileForMutation($taskRunFile, MovedAlong::ofSidecars($sidecars));
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        // The plan read the folder some time ago, and FileTransfer is asked last of all.
        if ((file_exists(WindowsLongPath::forPhp($file->newPath)) || is_link(WindowsLongPath::forPhp($file->newPath))) && !$this->fileTransfer->sameFileUnderAnotherCase($file->path, $file->newPath)) {
            return ItemResult::skipped(TaskSkip::of(self::NAME_TAKEN));
        }
        $left = $this->leftSidecar($file);
        if ($left !== null && $this->sendLeftSidecarsOn($file, $plan)) {
            $left = $this->leftSidecar($file);
        }
        if ($left !== null) {
            return ItemResult::skipped(TaskSkip::of(self::SIDECAR_WAITS, name: $left));
        }
        $places = $this->plexPlaces($file);
        // The sidecars are written down before the file moves, so a run stopped in between leaves
        // them for the next run to move rather than at a name no file has.
        $owed = $this->sidecarFiles->writeDownMoves($file->path, $file->newPath, $sidecars)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        // The sidecars go into the list for Undo in the same write as the file's move, before it.
        $written = $this->sidecarFiles->movesWrittenDown($owed->getValue());
        try {
            $moved = $this->move($taskRunFile, $file, $places, $written);
            if ($moved->isFailure()) {
                $this->sidecarFiles->settle($owed->getValue());

                return $moved;
            }
            $landed = $this->followingSidecars->move($sidecars);
            $this->countNfo($landed, $file);
            foreach (RenameMoveList::settleSidecars($this->getResultRecorder(), $written, $landed, $file->newPath) as $sidecar) {
                RenameMoveList::recordSidecar($this->getResultRecorder(), $sidecar->oldPath, $sidecar->newPath, $file->newPath);
            }
            $this->sidecarFiles->followed($owed->getValue());
            $failed = array_values(array_filter($sidecars, static fn(SidecarMove $sidecar): bool => !in_array($sidecar, $landed, true)));

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->withOutputs([new OutputFile($file->newPath, OutputKind::Move, plexPlaces: $places), ...OutputFile::movedSidecars($landed)])
                    ->report($this->report($file, $landed, $failed))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * @param list<SidecarMove> $sidecars
     * @return Result<ProcessOutcome>
     */
    private function wouldRename(EpisodeRenameFile $file, array $sidecars): Result
    {
        $this->done[$file->path] = $file;
        $this->countNfo($sidecars, $file);

        return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($this->report($file, $sidecars, []))->build());
    }

    /** @param list<SidecarMove> $moves The renames a dry run names together, so a name one of them frees and another takes ends as taken. */
    private function noteDry(array $moves): void
    {
        foreach ($moves as $move) {
            $this->dryNames[PathNormalizer::normalize($move->oldPath)] = true;
        }
        foreach ($moves as $move) {
            $this->dryNames[PathNormalizer::normalize($move->newPath)] = false;
        }
    }

    /**
     * Has the files of a ring trade names when the first of them comes, under its claim, and gives what
     * became of the one whose turn it is. What is beside each goes with it in the same step. Where one
     * of them cannot move, every file keeps its name, and each report names the one that stopped them.
     *
     * @param non-empty-list<string> $ring
     * @return Result<ProcessOutcome>
     */
    private function trade(TaskRunFile $taskRunFile, SeriesRenamePlan $plan, array $ring): Result
    {
        $path = $taskRunFile->getRealPath();
        $ringTurn = $this->ringTurn($taskRunFile);
        if (!isset($this->traded[$path]) && !isset($this->stoppedRings[$path])) {
            $stop = $this->tradeNames($taskRunFile, $plan, $ring, $ringTurn);
            if ($stop !== null) {
                $this->logger->info('Files that would trade file names keep them, because ' . LogText::path($stop->path) . ' cannot be renamed: ' . $stop->why, LogCategory::forClass(self::class));
                $this->stoppedRings += array_fill_keys($ring, $stop);
            }
        }
        $stop = $this->stoppedRings[$path] ?? null;

        return $stop === null
            ? $this->traded[$path] ?? ItemResult::skippedReason(TaskSkip::of(self::WAITS))
            : $ringTurn->kept($path, $stop, TaskSkip::of(self::NOT_RENAMED), TaskSkip::of(self::TRADE_STOPPED, file: basename($stop->path)));
    }

    /**
     * Renames the files of a ring, or gives what stops them while each has its old name. What became of
     * each is in {@see $traded} then.
     *
     * @param non-empty-list<string> $ring
     */
    private function tradeNames(TaskRunFile $taskRunFile, SeriesRenamePlan $plan, array $ring, RingTurn $ringTurn): ?RingStop
    {
        $files = [];
        foreach ($ring as $index => $path) {
            $file = $plan->files[$path];
            $beside = $this->besideInRing($file)->log($this->resultHandler, __METHOD__);
            if ($beside->isFailure()) {
                return RingStop::by($path, $beside);
            }
            $places = $this->plexPlaces($file, withOthers: $index === 0);
            $files[$path] = new TradingFile($path, $file->newPath, $beside->getValue(), $file->mediaFileId, $file->mediaItemId, array_intersect_key($this->plexmatch['places'], $places === [] ? [] : [$path => true] + $places));
        }
        $problem = $this->trades->problem(array_values($files));
        if ($problem !== null) {
            return RingStop::by($problem->path, ItemResult::skippedReason(match (true) {
                $problem->sidecar === null => TaskSkip::of(self::NAME_TAKEN),
                $problem->onAnotherDrive   => TaskSkip::of(self::FOLDER_ON_ANOTHER_DRIVE, folder: SidecarFiles::shownName($problem->sidecar, old: true)),
                default                    => TaskSkip::of(self::SIDECAR_TAKEN, name: basename($problem->sidecar->newPath)),
            }));
        }
        $alongside = array_merge(...array_values(array_map(static fn(TradingFile $file): array => MovedAlong::ofSidecars($file->sidecars), $files)));
        if ($this->runOptions->isDryRun()) {
            $stop = ($ringTurn->stop)($ring, $alongside);
            foreach ($stop === null ? $files : [] as $path => $file) {
                $this->traded[$path] = $this->wouldRename($plan->files[$path], $file->sidecars);
            }
            $this->noteDry($stop === null ? array_merge(...array_values(array_map(static fn(TradingFile $file): array => [new SidecarMove($file->path, $file->newPath), ...$file->sidecars], $files))) : []);

            return $stop;
        }
        $stop = ($ringTurn->claim)($ring, $alongside);
        if ($stop !== null) {
            return $stop;
        }
        $traded = $this->trades->carryOut(
            array_values($files),
            fn(TradingFile $file): Result => $this->renamed($taskRunFile, $file->path, $file->newPath),
            $this->getResultRecorder(),
            $this->run,
            function (array $at, array $sidecars, ?Result $failure) use ($plan, $ringTurn): void {
                $this->landTrade($at, $sidecars, $failure, $plan, $ringTurn);
            },
        )->log($this->resultHandler, __METHOD__);
        if ($traded->isFailure()) {
            return RingStop::by($taskRunFile->getRealPath(), $traded);
        }
        if ($traded->getValue() !== '') {
            $this->traded += array_fill_keys($ring, ItemResult::skippedReason(TaskSkip::of(self::TRADE_UNFINISHED)->withDetail(FileReportDetail::text($traded->getValue()))));
        }

        return null;
    }

    /**
     * What goes along with a file that trades names: its subtitles and other files, and its folders. One
     * that two versions of the episode share goes with the last of them, so it does not stay beside the
     * file that takes the name.
     *
     * @return Result<list<SidecarMove>>
     */
    private function besideInRing(EpisodeRenameFile $file): Result
    {
        $folder = dirname($file->path);
        $listed = $this->sidecarFiles->folderNames($folder);
        if ($listed->isFailure()) {
            return Result::fileSystemFailure('Could not plan the sidecar names')->withCause($listed);
        }
        $listing = new SidecarFolderListing();
        $listing->remember($folder, array_values(array_filter(
            $listed->getValue(),
            fn(string $name): bool => !isset($this->arrived[PathNormalizer::onDiskKey($folder . '/' . $name)]) && !isset($this->dryNames[PathNormalizer::normalize($folder . '/' . $name)]),
        )));
        $planned = $this->sidecarFiles->planTo($file->path, $file->newPath, $this->heldKeys, $listing);

        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not plan the sidecar names')->withCause($planned);
        }

        return Result::successWithArray(
            [...$planned->getValue(), ...$this->sidecarFiles->folderMoves($file->path, $file->newPath, listing: $listing)],
            'The files beside the video are known.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Has the library, the episode numbers, and the report of each file follow the trade that ended.
     *
     * @param array<string, string> $at Where each file is now, by the path it had.
     * @param array<string, list<SidecarMove>> $sidecars What went along with each.
     * @param Result<mixed>|null $failure
     */
    private function landTrade(array $at, array $sidecars, ?Result $failure, SeriesRenamePlan $plan, RingTurn $ringTurn): void
    {
        $outcomes = [];
        $isFirst = true;
        foreach ($at as $path => $newPath) {
            $file = $plan->files[$path];
            if ($newPath === $path) {
                $this->traded[$path] = $failure === null
                    ? Result::fileSystemFailure('Could not rename the file')
                    : Result::fileSystemFailure('Could not rename the file')->withCause($failure);
                continue;
            }
            $places = $newPath === $file->newPath ? $this->plexPlaces($file, withOthers: $isFirst) : [];
            $isFirst = false;
            $this->landed($file, $newPath);
            $went = $sidecars[$path] ?? [];
            $this->countNfo($went, $file);
            foreach ($went as $move) {
                $this->arrived[PathNormalizer::onDiskKey($move->newPath)] = true;
            }
            $outcomes[$path] = (new ProcessOutcomeBuilder())
                ->markChanged()
                ->withOutputs([new OutputFile($newPath, OutputKind::Move, plexPlaces: $places), ...OutputFile::movedSidecars($went)])
                ->report($this->report($newPath === $file->newPath ? $file : $file->to($file->toSeason, $file->toEpisodes === [] ? $file->episodes : $file->toEpisodes, $file->state, $newPath), $went, []))
                ->build();
            $this->traded[$path] = Result::successWithObject($outcomes[$path]);
        }
        ($ringTurn->settle)($outcomes);
    }

    /**
     * Whether a sidecar's new name is taken when the renames this dry run has named so far were
     * made, as the real run finds it: a name one of them takes is taken, and a name one of them
     * frees is free.
     */
    private function isTakenInADryRun(SidecarMove $move): bool
    {
        $named = $this->dryNames[PathNormalizer::normalize($move->newPath)] ?? null;

        return $named === null ? $this->sidecarFiles->isTaken($move) : !$named;
    }

    /** The sidecar of another file that would become this one's, or null. The video that had the name has left by now, and its sidecars with it. */
    private function leftSidecar(EpisodeRenameFile $file): ?string
    {
        $folder = dirname($file->newPath);
        $names = is_dir(WindowsLongPath::forPhp($folder)) ? $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__) : null;
        if ($names === null || $names->isFailure()) {
            return null;
        }
        $leftFolder = SidecarFiles::leftFolder($file->newPath);
        if ($leftFolder !== null) {
            return basename($leftFolder);
        }
        $own = $folder === dirname($file->path) ? SidecarFiles::sidecarNames(basename($file->path), $names->getValue()) : [];

        return array_values(array_diff(SidecarFiles::sidecarNames(basename($file->newPath), $names->getValue()), $own))[0] ?? null;
    }

    /**
     * Moves the sidecars an earlier rename left at the file's new name to the video they belong to,
     * and says whether any moved. The moves the rename tasks wrote down name the video that left
     * that name last, and the sidecars follow it only when it is now a file of this series at its
     * number, the same library item the move named, and still on disk. A sidecar that would take
     * a name another file has stays where it is.
     */
    private function sendLeftSidecarsOn(EpisodeRenameFile $file, SeriesRenamePlan $plan): bool
    {
        $recorder = $this->getResultRecorder();
        $video = RenameMoveList::videoThatLeft($recorder, $file->newPath);
        if ($video === null) {
            return false;
        }
        $owner = array_find($plan->files, fn(EpisodeRenameFile $other): bool => $other !== $file
            && (($other->state === EpisodeRenameState::Same && $other->path === $video['now']) || (isset($this->done[$other->path]) && $other->newPath === $video['now'])));
        if ($owner === null || ($video['item_id'] > 0 && $video['item_id'] !== $owner->mediaItemId) || !is_file(WindowsLongPath::forPhp($video['now']))) {
            return false;
        }
        $planned = $this->sidecarFiles->planTo($video['old_path'], $video['now'], $this->heldKeys)->log($this->resultHandler, __METHOD__);
        // A sidecar written at the old name after the video left is not the video's, such as one a
        // video that took the name and was deleted since left behind, so only an older one follows.
        $moves = array_values(array_filter(
            $planned->isSuccess() ? $planned->getValue() : [],
            static fn(SidecarMove $move): bool => $video['since'] !== null && self::writtenBy($move->oldPath, $video['since']),
        ));
        if ($moves === [] || array_any($moves, fn(SidecarMove $move): bool => $this->sidecarFiles->isTaken($move))) {
            return false;
        }
        // Written first, because the process may end while they move.
        if (!RenameMoveList::recordSidecarsAhead($recorder, $moves, $video['now'])) {
            return false;
        }
        $landed = $this->followingSidecars->move($moves);
        RenameMoveList::settleSidecars($recorder, $moves, $landed, $video['now']);
        foreach ($landed as $sidecar) {
            $this->logger->info('Moved ' . LogText::path($sidecar->oldPath) . ', which an earlier rename left behind, to ' . LogText::path($sidecar->newPath) . ' beside its video.', LogCategory::forClass(self::class));
        }

        return $landed !== [];
    }

    /**
     * Whether a file or folder was last written no later than `$time`, a Unix time. The time is the
     * second the run that moved the video began writing its moves, so a sidecar written in that same
     * second counts as older.
     */
    private static function writtenBy(string $path, int $time): bool
    {
        $written = @filemtime(WindowsLongPath::forPhp($path));

        return $written !== false && $written <= $time;
    }

    /** @param list<SidecarMove> $sidecars */
    private function countNfo(array $sidecars, EpisodeRenameFile $file): void
    {
        $this->nfoFiles += count(array_filter($sidecars, static fn(SidecarMove $sidecar): bool => EpisodeRenameNfoFiles::isOf($sidecar->oldPath, $file->path)));
    }

    /** Why no file of the series may be renamed, asked at its first rename. */
    private function turnRefusal(SeriesRenamePlan $plan): ?TaskSkip
    {
        if ($this->refused === null && $this->done === []) {
            if ($this->run === null || !$this->run->holds($plan->titlePath)) {
                return $this->refused = TaskSkip::of(self::CHANGED);
            }
            $turn = $this->run->turn($plan->titlePath);
            $why = FileReportDetail::text(ReaderMessage::of($turn));
            $this->refused = match (true) {
                $turn->isSuccess()        => null,
                $turn->isRuntimeFailure() => TaskSkip::of(self::BUSY)->withDetail($why),
                default                   => TaskSkip::of(self::NOT_READ_AGAIN)->withDetail($why),
            };
        }

        return $this->refused;
    }

    /**
     * The files of the series whose name another file of it shares but for the extension.
     *
     * @return array<string, true>
     */
    private static function sharing(SeriesRenamePlan $plan): array
    {
        $byName = [];
        foreach (array_keys($plan->files) as $path) {
            $byName[dirname((string) $path) . '/' . SidecarFiles::stem(basename((string) $path))][] = (string) $path;
        }

        return array_fill_keys(array_merge(...array_values(array_filter($byName, static fn(array $paths): bool => count($paths) > 1))), true);
    }

    /**
     * The numbers this rename gives the app's `.plexmatch`: the file's own, and with the series' first
     * rename those of the files that keep theirs, so no two lines name one number.
     *
     * @param bool $withOthers Whether the first rename is this one, where several files are renamed as one.
     * @return array<string, string> By the path each file has after it.
     */
    private function plexPlaces(EpisodeRenameFile $file, bool $withOthers = true): array
    {
        $places = isset($this->plexmatch['places'][$file->path]) && count($file->toEpisodes) === 1 ? [$file->newPath => $file->toSeason . ':' . $file->toEpisodes[0]] : [];
        foreach ($withOthers && $this->done === [] ? $this->plan?->inState(EpisodeRenameState::Same) ?? [] : [] as $same) {
            $line = $this->plexmatch['places'][$same->path] ?? '';
            $own = count($same->toEpisodes) === 1 ? $same->toSeason . ':' . $same->toEpisodes[0] : '';
            if ($line !== '' && $own !== '' && $line !== $own) {
                $places[$same->path] = $own;
            }
        }

        return $places;
    }

    /**
     * @param array<string, string> $places
     * @param list<SidecarMove> $sidecars The sidecars that follow the file, which go into the list for Undo with its move.
     * @return Result<null>
     */
    private function move(TaskRunFile $taskRunFile, EpisodeRenameFile $file, array $places, array $sidecars = []): Result
    {
        $folder = dirname($file->newPath);
        $created = $this->fileTransfer->createDirectory($folder)->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return Result::fileSystemFailure("Could not create the season folder\n" . LogText::path($folder))->withCause($created);
        }
        if ($this->run !== null && !$this->run->moving($file->path, $file->newPath)) {
            return Result::fileSystemFailure('The data folder took no note of the rename');
        }
        // Written first, because the process may end right after the rename. A rename that did not
        // happen has nothing an undo could find, and one the list did not take is not made.
        if (!RenameMoveList::recordWithSidecars($this->getResultRecorder(), $file->path, $file->newPath, $sidecars, $file->mediaItemId, array_intersect_key($this->plexmatch['places'], $places === [] ? [] : [$file->path => true] + $places))) {
            $this->run?->stayed();

            return Result::fileSystemFailure('The data folder took no note of the rename');
        }
        $moved = null;
        try {
            $moved = $this->renamed($taskRunFile, $file->path, $file->newPath);
        } finally {
            // A step that threw short of the new name leaves no entry for the undo to list.
            if ($moved === null && RenameMoveList::dropLastUnlessMade($this->getResultRecorder(), $file->newPath)) {
                RenameMoveList::settleSidecars($this->getResultRecorder(), $sidecars, [], $file->newPath);
                $this->run?->stayed();
            }
        }
        $moved->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            RenameMoveList::dropLast($this->getResultRecorder());
            RenameMoveList::settleSidecars($this->getResultRecorder(), $sidecars, [], $file->newPath);
            $this->run?->stayed();

            return Result::fileSystemFailure('Could not rename the file')->withCause($moved);
        }
        $this->landed($file, $file->newPath);

        return Result::success();
    }

    /** @return Result<mixed> */
    private function renamed(TaskRunFile $taskRunFile, string $path, string $newPath): Result
    {
        return dirname($path) === dirname($newPath)
            ? $this->fileTransfer->rename($path, $newPath)
            : $this->fileTransfer->move($path, $newPath, $this->transferOptions('rename-to-order', $taskRunFile->getRealPath(), preserveMtime: true));
    }

    /** Has the episode numbers follow a file that was renamed, and notes it as done. */
    private function landed(EpisodeRenameFile $file, string $newPath): void
    {
        $this->run?->moved($file->path, $newPath, $file->mediaFileId, $file->part);
        $this->done[$file->path] = $file;
        $this->arrived[PathNormalizer::onDiskKey($newPath)] = true;
        if (dirname($newPath) !== dirname($file->path)) {
            $this->left[dirname($file->path)] = true;
        }
        $this->logger->info('Renamed ' . LogText::path($file->path) . ' to ' . LogText::path($newPath), LogCategory::forClass(self::class));
    }

    /**
     * The plan of a run of this task on one series alone with the task's own options, as the Files on
     * Disk panel of an Episode Matching card queues it, so the card can say what the run will do. It
     * reads the library, the episode map, and the folders, and asks no media manager, because the
     * card reads from Tabularr's records whether one manages the series.
     *
     * @return Result<SeriesRenamePlan>
     */
    public static function planAlone(EpisodeRenamePlanner $planner, int $titleId): Result
    {
        return $planner->plan($titleId, EpisodeRenameOrders::EACH_SERIES, self::SEASON_FOLDERS_DEFAULT, self::IN_PART_DEFAULT);
    }

    /** @param array<string, true> $held The files the run holds. */
    private function planOf(int $titleId, array $held): ?SeriesRenamePlan
    {
        $planned = $this->planner->plan(
            $titleId,
            Cast::toString($this->taskRunOptions->get(self::ORDER, EpisodeRenameOrders::EACH_SERIES)),
            Cast::toBool($this->taskRunOptions->get(self::SEASON_FOLDERS, self::SEASON_FOLDERS_DEFAULT)),
            Cast::toBool($this->taskRunOptions->get(self::IN_PART, self::IN_PART_DEFAULT)),
            array_map(strval(...), array_keys($held)),
            LongNamesTaskOption::override($this->taskRunOptions),
            ChosenEpisodes::fromText(Cast::toString($this->taskRunOptions->get(self::CHOSEN_PARTS, '')))->parts,
        )->log($this->resultHandler, __METHOD__);

        return $planned->isSuccess() ? $this->stillFree($planned->getValue()) : null;
    }

    /**
     * The plan, stopped where the media manager that serves the series' folder holds the series now,
     * or does not answer whether it does. The stored records say a media manager let a series go
     * only after its next read, and a person may have added the series again since, so the task asks
     * once per series and run before it renames, and asks nothing about a series it leaves as it is.
     */
    private function stillFree(SeriesRenamePlan $plan): SeriesRenamePlan
    {
        if ($plan->stop !== null || $plan->moves === []) {
            return $plan;
        }
        $manager = $this->managers->contextFor($plan->titlePath);
        $listing = $manager === null ? null : $this->listings->forType($manager->type);
        if ($manager === null || $listing === null) {
            return $plan;
        }
        $this->held[$plan->titleId] ??= $listing->holdsTitle($plan->titlePath)->log($this->resultHandler, __METHOD__);
        $held = $this->held[$plan->titleId];
        $who = ConnectionTypes::find($manager->type)->label ?? $manager->type;

        return match (true) {
            $held->isFailure()  => $plan->withStop(SeriesRenameStop::unansweredBy($who)),
            $held->getValue()   => $plan->withStop(SeriesRenameStop::namedBy($who)),
            default             => $plan,
        };
    }

    /** Why the series keeps its names, said of each of its files. */
    private function stopped(SeriesRenamePlan $plan): TaskSkip
    {
        $state = $plan->stop->state ?? EpisodeRenameState::NotHeld;
        $first = $plan->inState($state)[0] ?? null;

        return match ($state) {
            EpisodeRenameState::NotHeld, EpisodeRenameState::Review => TaskSkip::of(self::ORDER_LACKS, files: $this->lacking($plan))->withDetail(FileReportDetail::text($this->unheld($plan))),
            EpisodeRenameState::Apart => TaskSkip::of(self::APART)->withDetail(FileReportDetail::text(basename($first->path ?? ''))),
            EpisodeRenameState::Conflict => TaskSkip::of(self::SAME_NUMBER, number: $plan->sharedNumber()),
            EpisodeRenameState::NoNumber => TaskSkip::of(self::NO_NUMBER)->withDetail(FileReportDetail::text(basename($first->path ?? ''))),
            EpisodeRenameState::FolderNumber => TaskSkip::of(self::FOLDER_NUMBER)->withDetail(FileReportDetail::text(dirname($first->path ?? ''))),
            EpisodeRenameState::TooLong => TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text(basename($first->path ?? '')))->withDetail(FileReportDetail::text($first->detail ?? '')),
            EpisodeRenameState::NotInRun => $this->notInRun($plan),
            default => TaskSkip::of(self::NAME_TAKEN)->withDetail(FileReportDetail::text(basename($first->path ?? ''))),
        };
    }

    /** The skip that names the files of the series the run does not hold, with why each was left out where the run knows it. */
    private function notInRun(SeriesRenamePlan $plan): TaskSkip
    {
        $files = $plan->inState(EpisodeRenameState::NotInRun);
        $skip = TaskSkip::of(self::NOT_IN_RUN)->withDetail(FileReportDetail::text(ListWords::firstAndMore(array_map(static fn(EpisodeRenameFile $file): string => basename($file->path), $files))));
        $whys = array_map(fn(EpisodeRenameFile $file): string => $this->batchInWork()?->whyLeftOut($file->path) ?? '', $files);
        foreach (array_unique(array_filter($whys, static fn(string $why): bool => $why !== '')) as $why) {
            $skip = $skip->withDetail(FileReportDetail::text($why));
        }

        return $skip;
    }

    /** Why a file of a series that is renamed in part keeps its name. */
    private function left(EpisodeRenameFile $file): TaskSkip
    {
        $holder = $file->waits() ? $this->plan?->file($file->detail) : null;
        if ($holder !== null) {
            $why = $holder->state === EpisodeRenameState::NotInRun
                ? $this->batchInWork()?->whyLeftOut($holder->path) ?? 'This run does not rename it.'
                : $this->left($holder)->report()->summary;

            return TaskSkip::of(self::PLACE_KEPT, file: basename($holder->path))->withDetail(FileReportDetail::text($why));
        }

        return match ($file->state) {
            EpisodeRenameState::Apart => TaskSkip::of(self::APART),
            EpisodeRenameState::Conflict => TaskSkip::of(self::SAME_NUMBER, number: $file->newNumber()),
            EpisodeRenameState::NoNumber => TaskSkip::of(self::NO_NUMBER),
            EpisodeRenameState::FolderNumber => TaskSkip::of(self::FOLDER_NUMBER),
            EpisodeRenameState::TooLong => TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($file->detail)),
            EpisodeRenameState::NameTaken => TaskSkip::of(self::NAME_TAKEN),
            default => TaskSkip::of(self::LEFT),
        };
    }

    private function lacking(SeriesRenamePlan $plan): string
    {
        $lacking = count(array_filter($plan->inState(EpisodeRenameState::NotHeld, EpisodeRenameState::Review), static fn(EpisodeRenameFile $file): bool => $file->counts()));

        return sprintf('%s of %s', CountFormatter::format($lacking), CountFormatter::withNoun($plan->counted(), 'file', 'files'));
    }

    private function unheld(SeriesRenamePlan $plan): string
    {
        $numbers = static fn(EpisodeRenameState $state): string => ListWords::firstAndMore(array_map(static fn(EpisodeRenameFile $file): string => $file->number(), $plan->inState($state)));
        $sentences = [];
        foreach ([
            [EpisodeRenameState::NotHeld, '%s has no place in it.', '%s have no place in it.'],
            [EpisodeRenameState::Review, 'Tabularr is not sure which episode %s holds.', 'Tabularr is not sure which episodes %s hold.'],
        ] as [$state, $one, $many]) {
            $count = count($plan->inState($state));
            if ($count > 0) {
                $sentences[] = sprintf(CountFormatter::noun($count, $one, $many), $numbers($state));
            }
        }

        return implode(' ', $sentences);
    }

    /**
     * @param list<SidecarMove> $sidecars
     * @param list<SidecarMove> $failed
     */
    private function report(EpisodeRenameFile $file, array $sidecars, array $failed): FileReport
    {
        $dryRun = $this->runOptions->isDryRun();
        $words = $dryRun ? 'Would be renamed' : 'Renamed';
        $folders = count(array_filter($sidecars, static fn(SidecarMove $move): bool => $move->isFolder));
        $along = array_filter([
            count($sidecars) > $folders ? CountFormatter::withNoun(count($sidecars) - $folders, 'sidecar file', 'sidecar files') : '',
            $folders > 0 ? CountFormatter::withNoun($folders, 'sidecar folder', 'sidecar folders') : '',
        ]);
        if ($along !== []) {
            $words .= ', with ' . implode(' and ', $along);
        }
        if (dirname($file->path) !== dirname($file->newPath)) {
            $words .= ($sidecars === [] ? ' and ' : ', and ') . 'moved to ' . basename(dirname($file->newPath));
        }
        $report = FileReport::summary($words);
        if (count($file->episodes) > 1) {
            $report = $report->withDetail(FileReportDetail::text('Its episodes are next to each other in the order.'));
        }
        $report = FollowingSidecars::reported($report, 'Sidecars', $sidecars);
        if ($failed !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Sidecars not renamed', array_map(
                static fn(SidecarMove $move): array => ['text' => basename($move->oldPath)],
                $failed,
            ), FileReportTagTone::Kept));
        }

        return RenameReport::withNewName($report, $dryRun, basename($file->newPath));
    }

    /** Writes the series' own line, which a batch says again once its files are done. */
    private function recordSeries(SeriesRenamePlan $plan): void
    {
        $group = $this->seriesGroup($plan);
        $this->recordGroupResult(SeriesRenameGroup::KEY_PREFIX . $plan->titlePath, $plan->title, $group->toArray());
        if ($this->done === []) {
            return;
        }
        $servers = $this->repository->serversOf([$plan->titleId])->log($this->resultHandler, __METHOD__);
        $server = array_find(
            array_map(ConnectionTypes::find(...), $servers->isSuccess() ? $servers->getValue()[$plan->titleId] ?? [] : []),
            static fn(?ConnectionTypeDescriptor $type): bool => $type !== null && $type->keepsEditsByNumber,
        );
        if ($server !== null) {
            $this->renumbered += count($this->done);
            $this->recordGroupResult(SeriesRenameGroup::SERVER_KEY, $server->label, [
                'episodes' => $this->renumbered,
                'dry_run'  => $this->runOptions->isDryRun(),
                'asked'    => $this->runOptions->isAskConnectionsToRescan(),
            ]);
        }
    }

    private function seriesGroup(SeriesRenamePlan $plan): SeriesRenameGroup
    {
        if ($plan->stop !== null) {
            $compare = in_array($plan->stop->state, [EpisodeRenameState::NotHeld, EpisodeRenameState::Review, EpisodeRenameState::Apart, EpisodeRenameState::Conflict], true);

            return new SeriesRenameGroup(
                $plan->titlePath,
                $plan->title,
                'Skipped. ' . $this->stopSentence($plan),
                'skipped',
                in_array($plan->stop->state, [EpisodeRenameState::NotHeld, EpisodeRenameState::Review], true) ? $this->unheld($plan) : '',
                $compare ? $plan->titleId : 0,
            );
        }
        $live = !$this->runOptions->isDryRun() && $this->done !== [];
        $files = $live ? count($this->done) : count($plan->moves);
        $sentences = [sprintf('%s of %s stand in %s.', CountFormatter::format($plan->held()), CountFormatter::withNoun($plan->counted(), 'file', 'files'), $plan->orderLabel)];
        $sentences[] = $files === 0
            ? 'None changes its number.'
            : self::changes($files, $live, array_values(array_filter($plan->changingSeason(), fn(EpisodeRenameFile $file): bool => !$live || isset($this->done[$file->path]))));

        return new SeriesRenameGroup($plan->titlePath, $plan->title, implode(' ', $sentences), $files === 0 ? 'unchanged' : 'changed', $files > 0 && $this->plexmatch['foreign'] ? RenameReport::FOREIGN_PLEXMATCH : '');
    }

    /** @param list<EpisodeRenameFile> $moving The files that take another season. */
    private static function changes(int $files, bool $live, array $moving): string
    {
        $one = $files === 1;
        $words = CountFormatter::format($files) . ($live ? ($one ? ' changed its number' : ' changed their numbers') : ($one ? ' changes its number' : ' change their numbers'));
        $folders = static fn(string $path): string => basename(dirname($path));
        $moving = array_values(array_filter($moving, static fn(EpisodeRenameFile $file): bool => dirname($file->path) !== dirname($file->newPath)));
        if ($moving === []) {
            return $words . '.';
        }
        $from = array_values(array_unique(array_map(static fn(EpisodeRenameFile $file): string => $folders($file->path), $moving)));
        $to = array_values(array_unique(array_map(static fn(EpisodeRenameFile $file): string => $folders($file->newPath), $moving)));

        return sprintf(
            '%s, and %s %s from %s to %s.',
            $words,
            CountFormatter::format(count($moving)),
            $live ? 'moved' : (count($moving) === 1 ? 'moves' : 'move'),
            ListWords::bounded($from),
            ListWords::bounded($to),
        );
    }

    private function stopSentence(SeriesRenamePlan $plan): string
    {
        if ($plan->stop !== null && $plan->stop->heldBy !== []) {
            return $this->searchMatchSkipFor(SearchMatchHolds::namesText($plan->stop->heldBy))->report()->summary . '.';
        }
        if ($plan->stop !== null && $plan->stop->state === null) {
            return match (true) {
                $plan->stop->unanswered => $plan->stop->who . ' did not answer, so Tabularr cannot tell whether it still manages this series',
                $plan->stop->who !== '' => $plan->stop->who . ' manages this series and would rename its files back',
                default                 => $plan->stop->reason,
            } . '.';
        }

        return $this->stopped($plan)->report()->summary . '.';
    }
}
