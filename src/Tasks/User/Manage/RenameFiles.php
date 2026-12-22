<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\EpisodeTitles;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\DiscardingLogger;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\FilenameTemplate;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\RenameEditEngine;
use App\Library\Rename\RenameTargetName;
use App\Library\Rename\RenameTurns;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\SubtitleRenamePolicy;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\Library\Rename\TemplateDetailedMediaInfoNeed;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\KeepsFilesTogetherInterface;
use App\Tasks\Batch\Contracts\KeepsItsOwnUndoListInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Contracts\WritesMovesAheadInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\RingTurn;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\RingStop;
use App\Tasks\Batch\Results\ShortenedNameReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\RenameEntry;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\User\Rename\EpisodeRenameRun;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\RecordedTrades;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameReport;
use App\Tasks\User\Rename\TradingFile;

/**
 * Renames files in place, keeping them in the same directory.
 *
 * It is plan-driven. An explicit plan supplies each file's new basename, a rules plan
 * supplies a {@see \App\Library\Rename\RenameRules} set the worker recomputes
 * authoritatively per file, and a template plan renders a filename template through
 * FilenameTemplateEngine against contexts loaded once for the plan.
 *
 * Accounting is per file rather than all-or-nothing. An invalid computed name or an on-disk
 * collision skips that one file with a reason and the rest proceed. A rename changes the
 * path rather than the content, so it declares an {@see OutputKind::Move} output and defers
 * the database lineage to the reconciler. Each completed move lands in the job's
 * {@see RenameMoveList}, which Undo replays.
 *
 * A plan with `rename_sidecars` renames each video's sidecars with it through
 * {@see SidecarFiles}, read from the folder when the video is renamed. Each declares an
 * {@see OutputKind::MoveAuxiliary} output, and a sidecar name that is taken skips its video.
 *
 * Each new name is fitted through {@see RenamedNameFitter} under the run's Long Name Handling option,
 * so the run writes the name the dialog previewed. An undo restores names exactly and is never
 * fitted.
 *
 * @return Result<ProcessOutcome>
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key                : 'ee3206ea',
    label              : 'Rename Files',
    writesFiles        : true,
    schedulable        : Schedulable::NeedsAPlan,
    renamesOnly        : true,
    description        : 'Selected files are renamed in place.',
    changeVerb         : 'renamed',
    icon               : 'fa-i-cursor',
    category           : 'manage',
    // Accept every extension. A plan may target a .srt or .nfo sidecar rather than only
    // video.
    // A plan names each file and its new name, so a file renamed before is renamed again.
    defaults           : ['include_extensions' => [], 'skip_processed' => false, LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING],
    offersUndo       : true,
    mutatesFiles       : true,
    leavesDiscTreesWhole: true,
    planClass          : RenamePlan::class,
    requiresPlan       : true,
    // The plan is the input. See MoveFiles.
    sharedOptions      : false,
    // The filter knobs are meaningless against a validated plan, but the in-use check is
    // not: acting on a file another program is mid-write is the accident it prevents, and
    // the dialog's checkbox needs a per-run way through. It is accepted as a master key,
    // not redeclared in optionsSchema and given no `defaults` entry, so it keeps resolving
    // through the normal option chain and the user's tasks.default_check_file_use stays the
    // authority when no checkbox value is sent.
    acceptedSharedOptions: ['check_file_use'],
    optionsSchema      : [LongNamesTaskOption::FIELD],
)]
class RenameFiles extends AbstractBatchProcessor implements KeepsItsOwnUndoListInterface, KeepsFilesTogetherInterface, RunCompletionProcessorInterface, ProvidesOwnFilesInterface, UsesDetailedMediaInfoInterface, WritesMovesAheadInterface
{
    use SkipsSearchMatchedTitles;

    /**
     * A template plan fills its tokens from the stored MediaInfo, so a file whose fast read can
     * hide a value one of the template's tokens reads is renamed only once its Detailed
     * MediaInfo is read. A plan of explicit names, rules, or edits needs nothing.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        $plan = $this->taskPlanRegistry->getPlan();

        return $plan instanceof RenamePlan && $plan->mode === RenamePlan::MODE_TEMPLATE
            ? TemplateDetailedMediaInfoNeed::of(FilenameTemplate::parse($plan->templatesText()))
            : DetailedMediaInfoNeed::none();
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return "Waits for a file's Detailed MediaInfo before it renames the file by a template that has an audio codec, audio channels, or dynamic range token, because a fast read can get those wrong. A token that names a column, such as the frame rate, waits too.";
    }

    #[SkipReason(when: 'An undo finds no file at the name the rename gave it, because the file was moved, renamed, or deleted since.', blocked: true)]
    public const string UNDO_MOVED_REASON = 'The file is no longer at the name the rename gave it';

    #[SkipReason(when: 'The undo of Shorten Long Paths for Windows finds the earlier name of the file, or of a subtitle or another file beside it, past the length a file name can have in its folder, so the file keeps its shorter name. The reason names the earlier name and its length.', blocked: true)]
    public const string UNDO_NAME_TOO_LONG = 'The earlier name is too long to put back';

    #[SkipReason(when: 'An undo of a rename to an episode order would give the file back a number that another file of the series has by now, so two files would be one episode.', blocked: true)]
    private const string NUMBER_TAKEN = 'Another file has the number {number}';

    #[SkipReason(when: 'An undo of a rename to an episode order cannot save watch history first, so it renames nothing. The cause follows the reason.', blocked: true)]
    private const string NOT_SAVED = 'Watch history could not be saved';

    #[SkipReason(when: 'An undo of a rename to an episode order finds *Set Episode Order in Media Servers*, a .plexmatch task, or another rename to an order at work on the series. Which one follows the reason.', blocked: true)]
    private const string BUSY = 'Another task is working on the series';

    #[SkipReason(when: 'An undo of a rename to an episode order over several series cannot read the marks of this one again, so it is left as it is. The cause follows the reason.', blocked: true)]
    private const string NOT_READ_AGAIN = 'Its watch history could not be read again';

    #[SkipReason(when: 'The files or the title folder of the series moved or changed after the run began, so what the run saved for the series no longer fits it. A new run takes the series as it is now.', blocked: true)]
    private const string CHANGED = 'The series changed after the run began';

    #[SkipReason(when: 'The run\'s rename list has no entry for the file, as when it was moved or renamed after the run was queued.', blocked: true)]
    private const string NO_PLAN_ENTRY = 'No plan entry for this file';

    #[SkipReason(when: 'The file was deleted or moved after the run was queued.', blocked: true)]
    private const string SOURCE_MISSING = 'Source file is missing on disk';

    #[SkipReason(when: 'The edits of the bulk rename dialog remove every character of the name before its extension.', blocked: true)]
    private const string EDITS_EMPTY = 'The edits would leave the file with no name';

    #[SkipReason(when: 'A template rename cannot read the library records its tokens fill from, so no file of the run is renamed.', blocked: true)]
    private const string NO_TEMPLATE_CONTEXT = 'Template context could not be loaded';

    #[SkipReason(when: 'A template rename finds no library record for the file, so every token would render empty.', blocked: true)]
    private const string NO_LIBRARY_RECORD = 'No library record for this file';

    #[SkipReason(when: 'A template rename meets a file of a disc tree, such as a Blu-ray\'s `.m2ts`, which keeps its name.')]
    private const string DISC_MEMBER = 'A disc\'s own files keep their names';

    #[SkipReason(when: 'A template rename meets an extra, such as a trailer or a featurette, which keeps its name.')]
    private const string EXTRA = 'An extra keeps its own name';

    #[SkipReason(when: 'A template rename meets one part of a film split over several files, such as `cd1` and `cd2`.')]
    private const string FILM_PART = 'Each part of a multi-part film keeps its name';

    #[SkipReason(when: 'A template rename meets one part of an episode split over several files, such as `pt1` and `pt2`, because no template token holds the part number and both parts would take one name.')]
    private const string EPISODE_PART = 'Each part of an episode in parts keeps its name';

    #[SkipReason(when: 'A rename by the *Naming Formats* meets a file that is not an episode or a movie, such as a music file or a file in a library of other videos, which no Naming Format names.')]
    private const string NO_NAMING_FORMAT = 'No Naming Format names this kind of file';

    #[SkipReason(when: 'The template uses a field that holds a path, such as the file\'s folder.', blocked: true)]
    private const string TEMPLATE_HAS_PATH = 'This template includes a file path';

    #[SkipReason(when: 'The template uses a field that holds a JSON document.', blocked: true)]
    private const string TEMPLATE_HAS_JSON = 'This template includes a JSON document';

    #[SkipReason(when: 'The template uses a field the library calculates rather than stores.', blocked: true)]
    private const string TEMPLATE_HAS_CALCULATED = 'This template includes a calculated field';

    #[SkipReason(when: 'The file holds two or more episodes and no `E` or `x` stands right before the template\'s `{episode}`, which a range such as `S01E01-E02` starts its second number with. What the template needs follows the reason.', blocked: true)]
    private const string MULTI_EPISODE = 'The template cannot name a range of episodes';

    #[SkipReason(when: 'The file holds two or more episodes whose numbers have a gap or a blank, such as 1 and 3, which no range names.', blocked: true)]
    private const string EPISODES_NOT_IN_A_ROW = 'The file\'s episodes are not numbered in a row';

    #[SkipReason(when: 'The template uses the absolute number, and the file holds two or more episodes whose absolute numbers have a gap or a blank, so the name would give one number for them all.', blocked: true)]
    private const string ABSOLUTE_NOT_IN_A_ROW = 'The file\'s absolute numbers are not in a row';

    #[SkipReason(when: 'The file holds two or more episodes, and the template has the air date and prints no episode number, as the Daily Episode Format does. Sonarr would read the new name as the first episode alone and count the others as missing.', blocked: true)]
    private const string FIRST_AIR_DATE_ALONE = 'The file holds more than one episode, and this template would name it by the first air date alone';

    #[SkipReason(when: 'The template uses the season or episode number, or another value the media kind requires, and the library has none for the file, as for a film or a file in a work folder. A template with the air date and no number needs the date, because it tells the episodes apart by it.', blocked: true)]
    private const string MISSING_VALUE = '{field} is missing';

    #[SkipReason(when: 'Every token of the template renders empty for the file.', blocked: true)]
    private const string NO_METADATA = 'No metadata resolved for this file';

    #[SkipReason(when: 'The template renders nothing but spaces and punctuation, which cleaning removes.', blocked: true)]
    private const string EMPTY_RENDER = 'The template renders an empty name';

    #[SkipReason(when: 'The template gives the file no name for a reason not listed here, which follows the reason.', blocked: true)]
    private const string TEMPLATE_GIVES_NO_NAME = 'The template gives this file no name';

    #[SkipReason(when: 'The new name is empty, `.`, or `..`, or holds a slash.', blocked: true)]
    private const string INVALID_NAME = 'The rename would produce an invalid filename';

    #[SkipReason(when: 'The new name starts with a dot where the old one did not, as `.mkv` from `Film.mkv`, which would leave the file with no name and hide it on Linux.', blocked: true)]
    private const string NO_NAME = 'The rename would leave the file with no name';

    #[SkipReason(when: 'The new name, or a sidecar\'s, is longer than the folder allows, and *Long Name Handling* is set to refuse it or its title cannot be cut short enough. With *Auto Resolve Conflicting Names* on, a numbered name keeps its number and is shortened in its title, and the reason is given when that title cannot be cut short enough either. The limit follows the reason.', blocked: true)]
    private const string TOO_LONG = 'The new name is too long';

    #[SkipReason(when: 'Another file already has the new name and *Auto Resolve Conflicting Names* is off. A change of case alone on the same file does not count.', blocked: true)]
    private const string NAME_TAKEN = 'A file with that name already exists';

    #[SkipReason(when: 'Files of the run would get each other\'s file names, such as two files that swap them, and one of these files cannot be renamed, so each of them keeps its file name. The reason names the file that cannot be renamed, and why follows it.', blocked: true)]
    private const string TRADE_STOPPED = 'It would trade file names with {file}, which cannot be renamed';

    #[SkipReason(when: 'The file would trade file names with other files of the run, and something that began after the run did keeps it from being renamed: a safety policy that protects it, a library that is read only now, or another run that works on it. Which one it is follows the reason.', blocked: true)]
    private const string NOT_RENAMED = 'It cannot be renamed now';

    #[SkipReason(when: 'The disk or the folder stopped answering while files got each other\'s file names, so one of them waits in a hidden folder beside the others. Tabularr gives it its file name by itself once it can. Why it waits follows the reason.', blocked: true)]
    private const string TRADE_UNFINISHED = 'A file that trades file names with this one waits for its file name';

    #[SkipReason(when: 'Files of an undo would get each other\'s earlier file names back in other folders, and a folder that belongs to one of them, such as its folder in `Subs`, would have to go to another drive. A folder is only ever renamed, never copied.', blocked: true)]
    private const string FOLDER_ON_ANOTHER_DRIVE = 'The folder {folder} cannot go to another drive';

    #[SkipReason(when: 'A sidecar that moves with the file, such as a subtitle, would take a name another file already has.', blocked: true)]
    private const string SIDECAR_TAKEN = 'The sidecar name {name} is taken';

    /** @var array<int, TemplateContext> */
    private array $templateContexts = [];

    /**
     * The template the file in work was named with and the Naming Format it came from, which its
     * report names, or null before a template plan resolved its name.
     *
     * @var array{template: string, label: string}|null
     */
    private ?array $itemTemplate = null;

    /**
     * The titles of the episodes of the file in work that its template wrote into the name,
     * which Long Name Handling cuts by, or null when the name came from no template.
     */
    private ?EpisodeTitles $itemTitles = null;

    /**
     * The plan those contexts were loaded for, held as a reference rather than as an
     * `spl_object_id()`.
     *
     * This processor is a singleton under FrankenPHP worker mode and in the task worker.
     * `RenameFromTemplate::beforeBatch()` frees the previous plan right before building
     * the next one, so an id is free to come back on the new object and a later job reads
     * the previous job's contexts. A held reference cannot have its id reused.
     */
    private ?RenamePlan $loadedPlan = null;

    private bool $templateContextsFailed = false;

    /** The plan {@see $landedChanges} belong to, held as a reference for the reason {@see $loadedPlan} is. */
    private ?RenamePlan $changesPlan = null;

    /** The plan {@see $rings} belong to, held as a reference for the reason {@see $loadedPlan} is. */
    private ?RenamePlan $ringsPlan = null;

    /** @var array<string, RenameRing> The ring each file of {@see $ringsPlan} trades names in, by path. */
    private array $rings = [];

    /** @var array<string, Result<ProcessOutcome>> What became of each file of a ring that traded names, by path. */
    private array $traded = [];

    /** @var array<string, RingStop> What keeps the ring of a file from trading names, by the path of each of its files. */
    private array $stoppedRings = [];

    /**
     * The rings {@see orderFreedFirst()} found among every file of the run, by path, because a batch
     * whose plan lacks one of them finds no ring in it.
     *
     * @var array<string, RenameRing>
     */
    private array $runRings = [];

    /** @var array<string, true> The paths the run's files left, by their on-disk key, which other files can have by now. */
    private array $leftPaths = [];

    /** @var array<string, true> The paths the run gave a file, by their on-disk key. */
    private array $arrived = [];

    /** @var list<array{kind: string, oldPath: string, newPath: string}> The renames that landed, under the names they were written with. */
    private array $landedChanges = [];

    private ?RenamePlan $heldPlan = null;

    /** @var array<string, true> The files of {@see $heldPlan} that keep their own names, from {@see SidecarFiles::heldKeys()}. */
    private array $heldKeys = [];

    /** The plan {@see $renumberRun} belongs to, held as a reference for the reason {@see $loadedPlan} is. */
    private ?RenamePlan $renumberPlan = null;

    /** What an undo of a rename to an episode order carries along, null for any other plan. */
    private ?EpisodeRenameRun $renumberRun = null;

    /**
     * The renames {@see writeMovesAhead()} wrote into the run's list for Undo whose step has not taken them
     * yet: the old path, the new path, and the sidecars that go with the file, by the normalized old path.
     *
     * @var array<string, array{string, string, list<SidecarMove>}>
     */
    private array $aheadRenames = [];

    /** The run's results the renames written ahead went into, which {@see settleMovesAhead()} takes them out of. */
    private ?TaskResultRecorder $aheadRecorder = null;

    /** Why such an undo renames nothing, or null when it may. */
    private ?string $renumberProblem = null;

    /** @var array<string, string> The files such an undo leaves, with the number another file has. */
    private array $renumberKept = [];

    /** @var array<string, true> The series whose `.plexmatch` by another tool such an undo has named. */
    private array $foreignPlexmatch = [];

    /** The folders {@see $heldPlan}'s run has listed for sidecars, each listed once. */
    private ?SidecarFolderListing $folderListing = null;

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly TaskPlanRegistry $taskPlanRegistry,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        private readonly FileTransfer      $fileTransfer,
        private readonly TemplateContextSource $templateContextLoader,
        private readonly SubtitleRenamePolicy $subtitleRenamePolicy,
        private readonly RenameEditEngine $renameEditEngine,
        private readonly SidecarFiles     $sidecarFiles,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly TaskRunOptions   $taskRunOptions,
        private readonly EpisodeRenameRunFactory $episodeRenameRuns,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly FollowingSidecars $followingSidecars,
        private readonly SearchMatchHolds $searchMatchHolds,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly RecordedTrades   $trades,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The plan's files in plan order, a file gone from disk included.
     *
     * A disk walk drops a missing file and sorts the rest by name. Each entry here reaches
     * the run, which skips a missing file as not found, and an undo replays its moves in
     * the order it lists them.
     */
    /** Every provided path goes through the run, so none is settled here. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return null;
    }

    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $paths = $this->taskPlanRegistry->resolvedPaths();
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof RenamePlan) {
            return $paths;
        }
        $ordered = $this->freedFirst($plan, $paths);

        // An undo replays its moves in the order it lists them, which is already the order that frees each name.
        return $plan->undoOf === 0 ? $ordered : $paths;
    }

    /**
     * The files of each ring of the run in one batch, because they get their new names in one step and the
     * library reads every old name before one is given away.
     */
    #[\Override]
    public function filesKeptTogether(): array
    {
        $plan = $this->taskPlanRegistry->getPlan();

        return self::pathsOf($plan instanceof RenamePlan ? $this->ringsOf($plan) : []);
    }

    /**
     * The files of each ring {@see orderFreedFirst()} found since {@see forgetRings()}.
     *
     * @return list<list<string>>
     */
    public function ringsFound(): array
    {
        return self::pathsOf($this->runRings);
    }

    /** Begins a run of another task that renames through this one. */
    public function forgetRings(): void
    {
        $this->runRings = [];
    }

    /**
     * @param array<string, RenameRing> $rings
     * @return list<list<string>>
     */
    private static function pathsOf(array $rings): array
    {
        $paths = [];
        foreach ($rings as $ring) {
            $paths[$ring->members[0]] = $ring->paths();
        }

        return array_values($paths);
    }

    /**
     * The files of the plan the registry holds, in the order {@see freedFirst()} gives. Rename
     * from Template asks it once for every file its run found, before the run's first batch,
     * because each batch then holds a plan of its own files alone.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function orderFreedFirst(array $paths): array
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof RenamePlan) {
            return $paths;
        }
        $ordered = $this->freedFirst($plan, $paths);
        $this->runRings += $this->rings;

        return $ordered;
    }

    /**
     * The ring each file of the plan trades names in, by path.
     *
     * @return array<string, RenameRing>
     */
    private function ringsOf(RenamePlan $plan): array
    {
        if ($this->ringsPlan !== $plan) {
            $this->freedFirst($plan, $plan->targetPaths());
        }

        return $this->rings;
    }

    /**
     * The plan's files in an order in which each file's new name is free when its turn comes.
     *
     * A file whose new name another file of the plan holds now goes after that file, so a plan
     * that shifts names along, such as E01 to E02 and E02 to E03, renames every file. Files that
     * trade names, which no order frees, are a {@see RenameRing}, and the first of them that the run
     * reaches has them all trade, see {@see trade()}.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function freedFirst(RenamePlan $plan, array $paths): array
    {
        $this->ringsPlan = $plan;
        $this->rings = [];
        $this->traded = [];
        $this->stoppedRings = [];
        $this->listFoldersFor($plan);
        $moves = [];
        foreach ($paths as $path) {
            // A path another file of the run left can hold a file that has its new name already.
            $entry = isset($this->leftPaths[PathNormalizer::onDiskKey($path)]) ? null : $this->taskPlanRegistry->entryForPath($path);
            $moves[$path] = $entry instanceof RenameEntry ? $this->targetOf($plan, $entry, $path) : $path;
        }
        $turns = $this->turnsOf($plan, $moves);
        $rings = $turns->rings;
        usort($rings, static fn(array $a, array $b): int => self::holdsAVideo($b) <=> self::holdsAVideo($a));
        foreach ($rings as $members) {
            // Subtitles the plan renames itself can be a ring of their own, which their videos take along.
            if (!array_any($members, fn(string $path): bool => isset($this->rings[$path]))) {
                $ring = new RenameRing($members, $this->planFilesBeside($members, $moves));
                $this->rings += array_fill_keys($ring->paths(), $ring);
            }
        }
        $ordered = [];
        $placed = [];
        $place = function (string $path) use (&$place, &$ordered, &$placed, $turns): void {
            $group = isset($this->rings[$path]) ? $this->rings[$path]->paths() : [$path];
            if (isset($placed[$path])) {
                return;
            }
            $placed += array_fill_keys($group, true);
            foreach ($group as $one) {
                $holder = $turns->waitsFor[$one] ?? null;
                if ($holder !== null) {
                    $place($holder);
                }
            }
            $ordered = [...$ordered, ...$group];
        };
        foreach ($paths as $path) {
            $place($path);
        }

        return $ordered;
    }

    /**
     * The turns of these moves, without a ring one of whose files is gone or, where the plan numbers a
     * name that is taken, would find its new name taken by a file outside the plan, because that file
     * then gets a number and the others can follow one after another.
     *
     * @param array<string, string> $moves
     */
    private function turnsOf(RenamePlan $plan, array $moves): RenameTurns
    {
        $withSidecars = $plan->renameSidecars || $plan->undoOf > 0;
        while (true) {
            $turns = RenameTurns::of($moves, $withSidecars);
            $out = array_filter(
                $turns->rings === [] ? [] : array_merge(...$turns->rings),
                fn(string $path): bool => !is_file(WindowsLongPath::forPhp($path))
                    || ($plan->numberConflicts && !isset($moves[$moves[$path]]) && $this->trades->isTaken($path, $moves[$path])),
            );
            if ($out === []) {
                return $turns;
            }
            foreach ($out as $path) {
                $moves[$path] = $path;
            }
        }
    }

    /**
     * The files beside the videos of a ring that the plan renames itself, each with its video.
     *
     * @param non-empty-list<string> $members
     * @param array<string, string> $moves
     * @return array<string, string>
     */
    private function planFilesBeside(array $members, array $moves): array
    {
        $along = [];
        foreach ($members as $member) {
            $beside = $this->sidecarFiles->plan($member, basename($moves[$member]), [], $this->folderListing)->log($this->resultHandler, __METHOD__);
            foreach ($beside->isSuccess() ? $beside->getValue() : [] as $move) {
                if (($moves[$move->oldPath] ?? $move->oldPath) !== $move->oldPath && !in_array($move->oldPath, $members, true)) {
                    $along[$move->oldPath] = $member;
                }
            }
        }

        return $along;
    }

    /** The path the plan gives the file, or the one it has when the plan gives it none. */
    private function targetOf(RenamePlan $plan, RenameEntry $entry, string $path): string
    {
        $name = $this->resolveNewName($plan, $entry, $path)['name'] ?? '';
        if ($name === '' || PathNormalizer::holdsASeparator($name)) {
            return $path;
        }
        $fitted = $this->fittedName($plan, $path, $name, LongNamesTaskOption::override($this->taskRunOptions));

        return ($entry->newFolder !== '' ? $entry->newFolder : dirname($path)) . '/' . ($fitted->isSuccess() ? $fitted->getValue() : $name);
    }

    /**
     * Writes the renames of a batch of files into the run's list for Undo before the first of them is
     * renamed, each file's sidecars before it in the same write, and what Sonarr and Radarr record for the
     * files, each with one sync, so a worker killed at any point leaves every rename it made in the list.
     * The new name of each file is worked out as its own step works it out, from the plan and the disk,
     * without a word in the log, because the step works it out again and logs what it finds. A file that
     * trades names with others, which its trade writes down, a file whose new name another file holds, a
     * run that renumbers episodes, which writes down each file's line as it moves, and a dry run write
     * nothing ahead, and neither does a file whose name cannot be worked out, which its step skips.
     */
    #[\Override]
    public function writeMovesAhead(array $paths, ?TaskResultRecorder $recorder): Result
    {
        $this->settleMovesAhead();
        $plan = $this->taskPlanRegistry->getPlan();
        if ($recorder === null || $this->runOptions->isDryRun() || !$plan instanceof RenamePlan || $this->renumberRunOf($plan) !== null) {
            return Result::success('No rename is known ahead.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $renames = $this->renamesAheadOf($plan, $paths);
        if ($renames === []) {
            return Result::success('No rename is known ahead.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $kept = $this->fileRecords->keep(array_combine(array_column($renames, 0), array_column($renames, 1)), $plan->placeOfRenamedFiles(), $plan->undoOf)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return $kept;
        }
        $this->aheadRecorder = $recorder;
        $last = array_key_last($renames);
        foreach ($renames as $key => [$oldPath, $newPath, $sidecars]) {
            $written = [];
            foreach ($sidecars as $sidecar) {
                if (!RenameMoveList::recordSidecar($recorder, $sidecar->oldPath, $sidecar->newPath, $newPath)) {
                    RenameMoveList::settleSidecars($recorder, $written, [], $newPath);
                    $this->settleMovesAhead();

                    return Result::databaseFailure('The data folder took no note of the renames ahead')->withCategory(LogCategory::forClass(self::class));
                }
                $written[] = $sidecar;
            }
            // The write that is synced to the disk takes the ones before it along.
            if (!RenameMoveList::record($recorder, $oldPath, $newPath, isSynced: $key === $last)) {
                RenameMoveList::settleSidecars($recorder, $written, [], $newPath);
                $this->settleMovesAhead();

                return Result::databaseFailure('The data folder took no note of the renames ahead')->withCategory(LogCategory::forClass(self::class));
            }
            $this->aheadRenames[$key] = [$oldPath, $newPath, $sidecars];
        }

        return Result::success('The renames of the batch are written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes each rename {@see writeMovesAhead()} wrote down whose file was not renamed out of the list for
     * Undo again, with its sidecars that did not move, as for a file the run left out or stopped at before
     * its step, which the batch processor asks for before the next batch is written down and at the end of
     * the run.
     */
    #[\Override]
    public function settleMovesAhead(): void
    {
        parent::settleMovesAhead();
        $recorder = $this->aheadRecorder;
        foreach ($this->aheadRenames as [$oldPath, $newPath, $sidecars]) {
            if (!$this->renameLanded($oldPath, $newPath, false)) {
                RenameMoveList::takeBack($recorder, $oldPath, $newPath);
            }
            RenameMoveList::settleSidecars($recorder, $sidecars, [], $newPath);
        }
        $this->aheadRenames = [];
    }

    /**
     * The renames of `$paths` a batch writes down ahead, each with its new path and its sidecars, by the
     * normalized old path, worked out with the log silenced, see {@see writeMovesAhead()}.
     *
     * @param list<string> $paths
     * @return array<string, array{string, string, list<SidecarMove>}>
     */
    private function renamesAheadOf(RenamePlan $plan, array $paths): array
    {
        $logger = $this->logger;
        $this->logger = new DiscardingLogger();
        try {
            $rings = $this->ringsOf($plan);
            $renames = [];
            foreach ($paths as $path) {
                $entry = $this->taskPlanRegistry->entryForPath($path);
                if (!$entry instanceof RenameEntry || isset($rings[$path])) {
                    continue;
                }
                $named = $this->named($plan, $entry, $path, LogCategory::forClass(self::class));
                if ($named instanceof Result || $this->trades->isTaken($path, $named->newPath())) {
                    continue;
                }
                $sidecars = $plan->renameSidecars && $plan->undoOf === 0
                    ? [...$named->sidecars, ...$this->sidecarFiles->folderMoves($path, $named->newPath())]
                    : $named->sidecars;
                if ($this->takenSidecar($sidecars) !== null) {
                    continue;
                }
                $renames[PathNormalizer::normalize($path)] = [$path, $named->newPath(), $sidecars];
            }

            return $renames;
        } finally {
            $this->logger = $logger;
        }
    }

    /**
     * Takes the rename of the file at `$oldPath` that {@see writeMovesAhead()} wrote down, for its step: true
     * when the list holds it as the step renames the file now, to `$newPath` with `$sidecars`, and false
     * when it holds none, or another, which goes out of the list again so the step writes its own.
     *
     * @param list<SidecarMove> $sidecars
     */
    private function takeAheadRename(string $oldPath, string $newPath, array $sidecars, ?TaskResultRecorder $resultRecorder): bool
    {
        $key = PathNormalizer::normalize($oldPath);
        $ahead = $this->aheadRenames[$key] ?? null;
        unset($this->aheadRenames[$key]);
        if ($ahead === null) {
            return false;
        }
        if ($ahead[1] === $newPath && $ahead[2] == $sidecars) {
            return true;
        }
        RenameMoveList::takeBack($resultRecorder, $ahead[0], $ahead[1]);
        foreach ($ahead[2] as $sidecar) {
            RenameMoveList::takeBackSidecar($resultRecorder, $sidecar->oldPath, $sidecar->newPath, $ahead[1]);
        }

        return false;
    }

    /**
     * Takes a rename that {@see writeMovesAhead()} wrote down out of the list again, with its sidecars, when
     * its step stops before the file is renamed. A rename the step wrote itself is not in the list yet then.
     *
     * @param list<SidecarMove> $sidecars
     */
    private function dropRename(bool $aheadWritten, ?TaskResultRecorder $resultRecorder, string $oldPath, string $newPath, array $sidecars): void
    {
        if ($aheadWritten) {
            RenameMoveList::takeBack($resultRecorder, $oldPath, $newPath);
            RenameMoveList::settleSidecars($resultRecorder, $sidecars, [], $newPath);
        }
    }

    /**
     * Takes a rename written down ahead back after the step that makes it threw, when nothing stands at the
     * new path, and says whether it did, as {@see RenameMoveList::dropLastUnlessMade()} does for the rename
     * the step wrote last.
     */
    private function takeBackUnlessMade(?TaskResultRecorder $resultRecorder, string $oldPath, string $newPath): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($newPath));
        if (file_exists(WindowsLongPath::forPhp($newPath))) {
            return false;
        }
        RenameMoveList::takeBack($resultRecorder, $oldPath, $newPath);

        return true;
    }

    /** A run asks connections to rescan as its plan says, which the dialog or the Undo set, so its own Undo asks the same. */
    #[\Override]
    protected function askedConnectionsForUndo(): bool
    {
        $plan = $this->taskPlanRegistry->getPlan();

        return $plan instanceof RenamePlan ? $plan->askConnections : parent::askedConnectionsForUndo();
    }

    /** Notify for the completed renames once output reconciliation has finished. */
    #[\Override]
    public function afterRun(): void
    {
        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof RenamePlan || $this->runOptions->isDryRun()) {
            $this->releaseTemplateContexts();
            return;
        }

        // The run records each rename as it lands, because a numbered or fitted name cannot be
        // worked out again from the plan once the files have moved. The old name of a file can be the
        // new name of another, so a file there says nothing against the rename.
        $taken = array_fill_keys(array_column($this->landedChanges, 'newPath'), true);
        $changes = $this->changesPlan === $plan
            ? array_values(array_filter($this->landedChanges, fn(array $change): bool => $this->renameLanded($change['oldPath'], $change['newPath'], isset($taken[$change['oldPath']]))))
            : [];
        if ($this->renumberPlan === $plan && $this->renumberRun !== null) {
            $this->renumberRun->finish($plan->askConnections);
        } elseif ($changes !== []) {
            $this->libraryChangeBroadcaster->afterMoveOrRename(
                $changes,
                $plan->askConnections,
                array_column($changes, 'newPath'),
            );
        }
        $this->releaseTemplateContexts();
    }

    /**
     * Whether the file now carries the new name rather than the old one.
     *
     * A case-insensitive filesystem answers both spellings of a case-only rename from one
     * file, so only the directory listing says which spelling it carries.
     */
    private function renameLanded(string $oldPath, string $newPath, bool $oldNameIsTaken): bool
    {
        if (!FileTransfer::isCaseOnlyRename($oldPath, $newPath)) {
            return ($oldNameIsTaken || !file_exists(WindowsLongPath::forPhp($oldPath))) && is_file(WindowsLongPath::forPhp($newPath));
        }
        $entries = @FolderListing::scan(WindowsLongPath::forPhp(dirname($newPath)));

        return is_array($entries)
            && in_array(basename($newPath), $entries, true)
            && !in_array(basename($oldPath), $entries, true);
    }

    /**
     * Drop the plan reference and its contexts once the run is over.
     *
     * One context per file times a whole plan is the largest thing this processor holds,
     * and a singleton holds it until the next run overwrites it.
     */
    private function releaseTemplateContexts(): void
    {
        $this->loadedPlan = null;
        $this->templateContexts = [];
        $this->templateContextsFailed = false;
        $this->changesPlan = null;
        $this->landedChanges = [];
        $this->heldPlan = null;
        $this->heldKeys = [];
        $this->folderListing = null;
        $this->renumberRun?->release();
        $this->renumberRun = null;
        $this->renumberPlan = null;
        $this->renumberProblem = null;
        $this->renumberKept = [];
        $this->foreignPlexmatch = [];
        $this->ringsPlan = null;
        $this->rings = [];
        $this->traded = [];
        $this->stoppedRings = [];
        $this->leftPaths = [];
        $this->arrived = [];
    }

    /**
     * What an undo of a rename to an episode order carries along, prepared before its first rename.
     * Null for every other plan, and the problem is set when nothing may be renamed.
     */
    private function renumberRunOf(RenamePlan $plan): ?EpisodeRenameRun
    {
        if (!$plan->renumbers || $this->renumberPlan === $plan) {
            return $plan->renumbers ? $this->renumberRun : null;
        }
        $this->renumberPlan = $plan;
        $this->renumberProblem = null;
        $titlePaths = array_values(array_unique(array_filter(array_map($this->titlePathResolver->getTitlePath(...), $plan->targetPaths()))));
        $run = $this->episodeRenameRuns->create();
        $begun = $run->begin($titlePaths, $plan->putWatchHistoryBack, SeriesWriters::UNDO_RENAME)->log($this->resultHandler, __METHOD__);
        $this->renumberRun = $begun->isSuccess() ? $run : null;
        $this->renumberProblem = $begun->isSuccess() ? null : ReaderMessage::of($begun);
        $newPaths = [];
        foreach ($begun->isSuccess() ? $plan->targetPaths() : [] as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if ($entry instanceof RenameEntry && $entry->newName !== null) {
                $newPaths[$entry->path] = ($entry->newFolder !== '' ? $entry->newFolder : dirname($entry->path)) . '/' . $entry->newName;
            }
        }
        $this->renumberKept = $run->keptByNumber($newPaths);

        return $this->renumberRun;
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->processPlanItem(
            $taskRunFile,
            fn(array $along): Result => $this->claimFileForMutation($taskRunFile, $along),
            $this->getResultRecorder(),
        );
    }

    /**
     * Has the files of a ring trade names when the first of them comes, under its claim, and gives what
     * became of the one asked about. The subtitles, the other files, and the folders beside each go with
     * it in the same step. Where one of them cannot move, every file keeps its name, and each report names
     * the file that stopped them.
     *
     * @param \Closure(list<string>): Result<mixed> $claim
     * @return Result<ProcessOutcome>
     */
    private function trade(TaskRunFile $taskRunFile, RenamePlan $plan, RenameRing $ring, RingTurn $ringTurn, \Closure $claim, ?TaskResultRecorder $resultRecorder, bool $markNeedsUpdate, string $logCategory, string $presetName): Result
    {
        $current = $taskRunFile->getRealPath();
        if (isset($this->traded[$current])) {
            return $this->traded[$current];
        }
        if (!isset($this->stoppedRings[$current])) {
            $prepared = $this->preparedRing($plan, $ring, $logCategory);
            $stop = $prepared instanceof RingStop ? $prepared : $this->heldRing($ring, $prepared, $ringTurn);
            if (is_array($prepared) && $stop === null && $this->runOptions->isDryRun()) {
                foreach ($prepared as $path => $one) {
                    $this->traded[$path] = $this->wouldRename($plan, $one, $presetName, $logCategory);
                    $this->leftPaths += SidecarFiles::heldKeys([$path, ...array_map(static fn(SidecarMove $move): string => $move->oldPath, $one->sidecars)]);
                }
            } elseif (is_array($prepared) && $stop === null) {
                if ($plan->mode === RenamePlan::MODE_TEMPLATE && $this->ringContextsChanged($plan, $prepared)) {
                    $this->ringsPlan = null;

                    return $this->processPlanItem($taskRunFile, $claim, $resultRecorder, $markNeedsUpdate, $logCategory, $presetName, $ringTurn);
                }
                $stop = $this->carryOutTrade($taskRunFile, $plan, $ring, $prepared, $ringTurn, $resultRecorder, $markNeedsUpdate, $logCategory, $presetName);
            }
            if ($stop === null) {
                return $this->traded[$current] ?? ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory($logCategory);
            }
            $this->logger->info('Files that would trade file names keep them, because ' . LogText::path($stop->path) . ' cannot be renamed: ' . $stop->why, $logCategory);
            $this->stoppedRings += array_fill_keys($ring->paths(), $stop);
        }

        return $this->keptInRing($ringTurn, $this->stoppedRings[$current], $current, $logCategory);
    }

    /**
     * What a file reports that keeps its name because the files of its ring cannot trade theirs.
     *
     * @return Result<ProcessOutcome>
     */
    private function keptInRing(RingTurn $ringTurn, RingStop $stop, string $path, string $logCategory): Result
    {
        return $ringTurn->kept($path, $stop, TaskSkip::of(self::NOT_RENAMED), TaskSkip::of(self::TRADE_STOPPED, file: basename($stop->path)))->withCategory($logCategory);
    }

    /**
     * Claims the files of a ring and what goes along with them, or only asks in a dry run, and gives what
     * keeps them from it.
     *
     * @param array<string, PreparedRename> $prepared
     */
    private function heldRing(RenameRing $ring, array $prepared, RingTurn $ringTurn): ?RingStop
    {
        $alongside = [];
        foreach ($prepared as $one) {
            array_push($alongside, ...MovedAlong::ofSidecars($one->sidecars));
        }

        return ($this->runOptions->isDryRun() ? $ringTurn->stop : $ringTurn->claim)($ring->paths(), $alongside);
    }

    /**
     * Whether the template fills other values into the name of a file of the ring by now, so the ring may
     * be another one, see {@see templateContextChanged()}.
     *
     * @param array<string, PreparedRename> $prepared
     */
    private function ringContextsChanged(RenamePlan $plan, array $prepared): bool
    {
        $changed = false;
        foreach ($prepared as $one) {
            $changed = $this->templateContextChanged($plan, $one->entry) || $changed;
        }

        return $changed;
    }

    /**
     * The new names of the files of a ring, by path, or what stops them. A name that a file of the ring
     * gives up is free, whoever takes it, and every other name that is taken stops the ring.
     *
     * @return array<string, PreparedRename>|RingStop
     */
    private function preparedRing(RenamePlan $plan, RenameRing $ring, string $logCategory): array|RingStop
    {
        $prepared = [];
        foreach ($ring->paths() as $path) {
            $entry = $this->taskPlanRegistry->entryForPath($path);
            if (!$entry instanceof RenameEntry) {
                return RingStop::by($path, ItemResult::skippedReason(TaskSkip::of(self::NO_PLAN_ENTRY)));
            }
            $named = $this->named($plan, $entry, $path, $logCategory);
            if ($named instanceof Result) {
                return RingStop::by($path, $named);
            }
            if (!isset($ring->along[$path])) {
                $beside = $this->besideInRing($plan, $named, $ring, $logCategory);
                if ($beside->isFailure()) {
                    return RingStop::by($path, $beside);
                }
                $named = $named->to($named->requestedName, $named->newName, $beside->getValue());
            }
            $prepared[$path] = $named;
        }
        $problem = $this->trades->problem(self::tradingFiles($ring, $prepared));
        if ($problem?->sidecar !== null) {
            $this->logger->debug('Sidecar target: ' . LogText::path($problem->sidecar->newPath), $logCategory);
        }

        return match (true) {
            $problem === null          => $prepared,
            $problem->sidecar === null => RingStop::by($problem->path, ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))),
            $problem->onAnotherDrive   => RingStop::by($problem->path, ItemResult::skippedReason(TaskSkip::of(self::FOLDER_ON_ANOTHER_DRIVE, folder: SidecarFiles::shownName($problem->sidecar, old: true)))),
            default                    => RingStop::by($problem->path, ItemResult::skippedReason(TaskSkip::of(self::SIDECAR_TAKEN, name: basename($problem->sidecar->newPath)))),
        };
    }

    /**
     * @param array<string, PreparedRename> $prepared
     * @param array<string, int> $items
     * @param array<string, array<string, string>> $lines
     * @return list<TradingFile>
     */
    private static function tradingFiles(RenameRing $ring, array $prepared, array $items = [], array $lines = []): array
    {
        $files = [];
        foreach ($prepared as $path => $one) {
            $files[] = new TradingFile($path, $one->newPath(), $one->sidecars, $one->entry->mediaFileId, $items[$path] ?? 0, $lines[$path] ?? [], $ring->along[$path] ?? '');
        }

        return $files;
    }

    /**
     * What goes along with a video of a ring: its subtitles and other files, and its folders. A file that
     * two versions of one name share goes with the last of them to leave it, so it does not stay
     * beside the video that takes the name. An undo also takes a file that was added beside the video since.
     *
     * @return Result<list<SidecarMove>>
     */
    private function besideInRing(RenamePlan $plan, PreparedRename $named, RenameRing $ring, string $logCategory): Result
    {
        $listing = new SidecarFolderListing();
        $folder = dirname($named->path);
        $listed = $this->sidecarFiles->folderNames($folder);
        if ($listed->isFailure()) {
            return Result::fileSystemFailure('Could not plan the sidecar names')->withCause($listed)->withCategory($logCategory);
        }
        $listing->remember($folder, array_values(array_filter(
            $listed->getValue(),
            function (string $name) use ($folder): bool {
                $key = PathNormalizer::onDiskKey($folder . '/' . $name);

                // A dry run moves nothing, so a file that went along in it is still listed where it was.
                return !isset($this->arrived[$key]) && !($this->runOptions->isDryRun() && isset($this->leftPaths[$key]));
            },
        )));
        $moves = [];
        if ($plan->undoOf > 0) {
            $planned = $this->sidecarFiles->planTo($named->path, $named->newPath(), listing: $listing);
            $moves = [...$named->sidecars, ...$planned->isSuccess() ? $planned->getValue() : []];
        } elseif ($plan->renameSidecars) {
            $planned = $this->sidecarFiles->plan($named->path, $named->newName, $this->heldKeys, $listing);
            $moves = $planned->isSuccess() ? $planned->getValue() : [];
        }
        if ($plan->undoOf > 0 || $plan->renameSidecars) {
            $moves = [...$moves, ...$this->sidecarFiles->folderMoves($named->path, $named->newPath(), listing: $listing)];
        }
        $byOldPath = [];
        foreach ($moves as $move) {
            if (!isset($ring->along[$move->oldPath])) {
                $byOldPath[$move->oldPath] ??= $move;
            }
        }

        return Result::successWithArray(array_values($byOldPath), count($byOldPath) . ' files go along.', LogLevel::Debug)->withCategory($logCategory);
    }

    /**
     * Renames the files of a ring and keeps what became of each in {@see $traded}, or gives what stops
     * them while every file has its old name.
     *
     * @param array<string, PreparedRename> $prepared
     */
    private function carryOutTrade(TaskRunFile $taskRunFile, RenamePlan $plan, RenameRing $ring, array $prepared, RingTurn $ringTurn, ?TaskResultRecorder $resultRecorder, bool $markNeedsUpdate, string $logCategory, string $presetName): ?RingStop
    {
        $renumberRun = $this->renumberRunOf($plan);
        $items = [];
        $places = [];
        foreach ($prepared as $path => $one) {
            $stop = $this->renumberStop($renumberRun, $one->entry);
            if ($stop !== null) {
                return RingStop::by((string) $path, $stop);
            }
            $item = $renumberRun?->itemOf($one->entry->mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($item?->isFailure() === true) {
                return RingStop::by((string) $path, self::itemNotRead($item, $logCategory));
            }
            $items[$path] = $item?->getValue() ?? 0;
            $titlePath = $renumberRun === null ? '' : $this->titlePathResolver->getTitlePath($one->entry->path);
            $places[$path] = array_intersect_key($titlePath === '' ? [] : $renumberRun?->plexmatch($titlePath)['places'] ?? [], [$path => true] + $one->entry->plexPlaces);
        }
        // Written down together before the first file moves, because each name keeps the record of the file that had it.
        $kept = $this->fileRecords->keep(array_map(static fn(PreparedRename $one): string => $one->newPath(), $prepared), $plan->placeOfRenamedFiles(), $plan->undoOf)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return RingStop::by($taskRunFile->getRealPath(), $kept);
        }
        $traded = $this->trades->carryOut(
            self::tradingFiles($ring, $prepared, $items, $places),
            fn(TradingFile $file): Result => $this->renamed($taskRunFile, $file->path, $file->newPath),
            $resultRecorder,
            $renumberRun,
            function (array $at, array $sidecars, ?Result $failure) use ($plan, $prepared, $ringTurn, $markNeedsUpdate, $logCategory, $presetName, $renumberRun): void {
                $this->landTrade($at, $sidecars, $failure, $plan, $prepared, $ringTurn, $markNeedsUpdate, $logCategory, $presetName, $renumberRun);
            },
            $plan->undoOf > 0,
        )->log($this->resultHandler, __METHOD__);
        if ($traded->isFailure()) {
            return RingStop::by($taskRunFile->getRealPath(), $traded);
        }
        if ($traded->getValue() !== '') {
            $skip = TaskSkip::of(self::TRADE_UNFINISHED)->withDetail(FileReportDetail::text($traded->getValue()));
            $this->traded += array_fill_keys($ring->paths(), ItemResult::skippedReason($skip)->withCategory($logCategory));
        }

        return null;
    }

    /**
     * Has the library, the episode numbers, and the report of each file follow the trade that ended.
     *
     * @param array<string, string> $at Where each file is now, by the path it had.
     * @param array<string, list<SidecarMove>> $sidecars What went along with each.
     * @param Result<mixed>|null $failure
     * @param array<string, PreparedRename> $prepared
     */
    private function landTrade(array $at, array $sidecars, ?Result $failure, RenamePlan $plan, array $prepared, RingTurn $ringTurn, bool $markNeedsUpdate, string $logCategory, string $presetName, ?EpisodeRenameRun $renumberRun): void
    {
        if ($plan->undoOf > 0) {
            $this->shortenedNames->putBackTogether(array_filter($at, static fn(string $newPath, string $path): bool => $newPath !== $path, ARRAY_FILTER_USE_BOTH))->log($this->resultHandler, __METHOD__);
        }
        $this->fileRecords->landed($at);
        // What the run listed of the folders before the trade names the same files, so it is read again.
        $this->heldPlan = null;
        $outcomes = [];
        foreach ($at as $path => $newPath) {
            if ($newPath === $path) {
                $this->traded[$path] = $failure === null
                    ? Result::fileSystemFailure('Could not rename the file')->withCategory($logCategory)
                    : Result::fileSystemFailure('Could not rename the file')->withCause($failure)->withCategory($logCategory);
                continue;
            }
            $one = $prepared[$path];
            $this->logger->info('Renamed ' . LogText::path($path) . ' to ' . LogText::name(basename($newPath)), $logCategory);
            $renumberRun?->moved($path, $newPath, $one->entry->mediaFileId);
            $this->landedChanges[] = ['kind' => 'file', 'oldPath' => $path, 'newPath' => $newPath];
            $this->noteMoved($path, $newPath);
            $went = $sidecars[$path] ?? [];
            foreach ($went as $move) {
                $this->logger->info('Renamed sidecar ' . LogText::path($move->oldPath) . ' to ' . LogText::name(basename($move->newPath)), $logCategory);
                $this->noteMoved($move->oldPath, $move->newPath);
            }
            $builder = (new ProcessOutcomeBuilder())->markChanged();
            if ($markNeedsUpdate) {
                $builder->markNeedsUpdate();
            }
            $outcomes[$path] = $builder
                ->withOutputs([new OutputFile($newPath, OutputKind::Move, plexPlaces: $one->entry->plexPlaces), ...OutputFile::movedSidecars($went)])
                ->report($this->withSidecars($this->reportOf($plan, $one->to($one->requestedName, basename($newPath), $one->sidecars), $presetName), $went, []))
                ->build();
            $this->traded[$path] = Result::successWithObject($outcomes[$path])->withCategory($logCategory);
            if (dirname($newPath) !== dirname($path)) {
                $this->fileTransfer->removeCreatedFolders($this->leftFolders($plan, dirname($path)));
            }
        }
        ($ringTurn->settle)($outcomes);
    }

    /** @param list<string> $paths */
    private static function holdsAVideo(array $paths): bool
    {
        return array_any($paths, static fn(string $path): bool => SidecarFiles::isVideo(basename($path)));
    }

    /** Notes that a file of the run left one path for another, so neither is taken for what it was. */
    private function noteMoved(string $oldPath, string $newPath): void
    {
        $this->leftPaths[PathNormalizer::onDiskKey($oldPath)] = true;
        $this->arrived[PathNormalizer::onDiskKey($newPath)] = true;
    }

    /**
     * The per-file executor for a seeded {@see RenamePlan}. Rename from Template drives
     * this path, supplies its own claim callback and result recorder, and names the preset
     * its template came from.
     *
     * @param \Closure(list<string>): Result<mixed> $claim Claims the file with the files its
     *        sidecar moves take along, so no other run changes a subtitle while it is renamed.
     * @param RingTurn|null $ringTurn What the batch answers about files that trade names, or null for this task's own.
     * @return Result<ProcessOutcome>
     */
    public function processPlanItem(
        TaskRunFile $taskRunFile,
        \Closure $claim,
        ?TaskResultRecorder $resultRecorder,
        bool $markNeedsUpdate = false,
        ?string $logCategory = null,
        string $presetName = '',
        ?RingTurn $ringTurn = null,
    ): Result {
        $logCategory ??= LogCategory::forClass(self::class);
        $ringTurn ??= $this->ringTurn($taskRunFile);
        $realPath = $taskRunFile->getRealPath();

        $entry = $this->taskPlanRegistry->entryForPath($realPath);
        if (!$entry instanceof RenameEntry) {
            $this->logger->warning('No plan entry for ' . LogText::path($realPath) . '; skipping.', $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::NO_PLAN_ENTRY))->withCategory($logCategory);
        }

        $plan = $this->taskPlanRegistry->getPlan();
        if (!$plan instanceof RenamePlan) {
            return Result::invalidArgumentFailure('Plan is missing or of the wrong type', LogLevel::Error)->withCategory($logCategory);
        }

        if ($this->changesPlan !== $plan) {
            $this->changesPlan = $plan;
            $this->landedChanges = [];
        }
        $ring = $this->ringsOf($plan)[$realPath] ?? null;
        if ($ring !== null) {
            return $this->trade($taskRunFile, $plan, $ring, $ringTurn, $claim, $resultRecorder, $markNeedsUpdate, $logCategory, $presetName);
        }

        $named = $this->named($plan, $entry, $realPath, $logCategory);
        if ($named instanceof Result) {
            return $named;
        }
        if ($plan->undoOf > 0 && !$this->runOptions->isDryRun()) {
            // The rename it undoes, or an undo before it, may have stopped in the middle, and a share
            // can then show the file at both names.
            $this->fileTransfer->forgetFormerName($realPath, $named->newPath());
            if (!is_file(WindowsLongPath::forPhp($realPath))) {
                return ItemResult::skippedReason(TaskSkip::of(self::UNDO_MOVED_REASON))->withCategory($logCategory);
            }
        }
        if ($this->trades->isTaken($realPath, $named->newPath())) {
            if (!$plan->numberConflicts) {
                $this->logger->info('The target name is already in use, so the file is skipped.', $logCategory);
                $this->logger->debug('Target: ' . LogText::path($named->newPath()), $logCategory);
                // A file of the ring that the run leaves out keeps the name this one would take.
                $runRing = $this->runRings[$realPath] ?? null;
                $stop = $runRing === null ? null : ($ringTurn->stop)($runRing->paths(), []);

                return $stop !== null && $stop->path !== $realPath
                    ? $this->keptInRing($ringTurn, $stop, $realPath, $logCategory)
                    : ItemResult::skippedReason(TaskSkip::of(self::NAME_TAKEN))->withCategory($logCategory);
            }
            $sidecarsAsked = $named->sidecars;
            $numbered = $this->numberedName(
                $named->requestedName,
                dirname($realPath),
                $plan->preserveSubtitleTags,
                fn(string $candidate): bool => $this->takenSidecar(self::retargeted($sidecarsAsked, basename($realPath), $candidate)) === null,
                fn(string $candidate, string $keptEnd): Result => $this->fittedName($plan, $realPath, $candidate, $named->longNames, $keptEnd),
            );
            if ($numbered->isFailure()) {
                return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($numbered->getMessage())), 'Skipped: ' . $numbered->getMessage(), LogLevel::Info)->withCategory($logCategory);
            }
            [$requestedName, $numberedName] = $numbered->getValue();
            $named = $named->to($requestedName, $numberedName, self::retargeted($sidecarsAsked, basename($realPath), $numberedName));
        }
        $newName = $named->newName;
        $folder = $named->folder;
        $newPath = $named->newPath();
        // The video's own folders follow the name it gets in the end, as Rename Files to Episode Order
        // takes them along. An undo names the folders it brings back in its own list.
        if ($plan->renameSidecars && $plan->undoOf === 0) {
            $named = $named->to($named->requestedName, $newName, [...$named->sidecars, ...$this->sidecarFiles->folderMoves($realPath, $newPath)]);
        }
        $sidecars = $named->sidecars;
        $taken = $this->takenSidecar($sidecars);
        if ($taken !== null) {
            $this->logger->info('The sidecar target name is already in use, so the file is skipped.', $logCategory);
            $this->logger->debug('Sidecar target: ' . LogText::path($taken->newPath), $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::SIDECAR_TAKEN, name: basename($taken->newPath)))->withCategory($logCategory);
        }

        if ($this->runOptions->isDryRun()) {
            return $this->wouldRename($plan, $named, $presetName, $logCategory);
        }

        $claimed = $claim(MovedAlong::ofSidecars($sidecars));
        if ($claimed->isFailureOrNoOp()) {
            return $claimed;
        }
        if ($plan->mode === RenamePlan::MODE_TEMPLATE && $this->templateContextChanged($plan, $entry)) {
            return $this->processPlanItem($taskRunFile, static fn(): Result => $claimed, $resultRecorder, $markNeedsUpdate, $logCategory, $presetName, $ringTurn);
        }

        $renumberRun = $this->renumberRunOf($plan);
        $stop = $this->renumberStop($renumberRun, $entry);
        if ($stop !== null) {
            return $stop;
        }
        $titlePath = $renumberRun === null ? '' : $this->titlePathResolver->getTitlePath($entry->path);
        $plexmatch = $titlePath === '' ? null : $renumberRun?->plexmatch($titlePath);
        $fileId = $taskRunFile->getMediaFileId() ?? ($plan->undoOf > 0 ? $entry->mediaFileId : 0);
        $item = $renumberRun?->itemOf($fileId)->log($this->resultHandler, __METHOD__);
        if ($item?->isFailure() === true) {
            return self::itemNotRead($item, $logCategory);
        }
        // The batch may have written the rename and what the media manager records for it down ahead.
        $aheadWritten = $this->takeAheadRename($realPath, $newPath, $sidecars, $resultRecorder);
        // What the media manager records for the file is written down too, so it has it again under the new name,
        // and an undo gives it the record it had before the run it undoes.
        $kept = $aheadWritten ? null : $this->fileRecords->keep([$realPath => $newPath], $plan->placeOfRenamedFiles(), $plan->undoOf)->log($this->resultHandler, __METHOD__);
        if ($kept?->isFailure() === true) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($kept)->withCategory($logCategory);
        }
        // The sidecars are written down before the video moves, so a run stopped in between leaves
        // them for the next run to move rather than at a name no video has.
        $owed = $this->sidecarFiles->writeDownMoves($realPath, $newPath, $sidecars)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            $this->dropRename($aheadWritten, $resultRecorder, $realPath, $newPath, $sidecars);

            return Result::fileSystemFailure('Could not rename the file')->withCause($owed)->withCategory($logCategory);
        }
        try {
            // The ledger takes the rename last of all, once no check can refuse it. A rename that was
            // written down and then refused would stand in the ledger as made.
            if ($renumberRun !== null && !$renumberRun->moving($realPath, $newPath)) {
                $this->sidecarFiles->settle($owed->getValue());
                $this->dropRename($aheadWritten, $resultRecorder, $realPath, $newPath, $sidecars);

                return Result::fileSystemFailure('The data folder took no note of the rename')->withCategory($logCategory);
            }
            // Written first, with the sidecars that follow the file, because the process may end right
            // after the rename. A rename the list did not take is not made, because Undo could not find it.
            $written = $aheadWritten ? $sidecars : $this->sidecarFiles->movesWrittenDown($owed->getValue());
            $listed = $aheadWritten || RenameMoveList::recordWithSidecars(
                $resultRecorder,
                $realPath,
                $newPath,
                $written,
                $item?->getValue() ?? 0,
                array_intersect_key($plexmatch['places'] ?? [], [$realPath => true] + $entry->plexPlaces),
            );
            if (!$listed) {
                $renumberRun?->stayed();
                $this->sidecarFiles->settle($owed->getValue());

                return Result::fileSystemFailure('The data folder took no note of the rename')->withCategory($logCategory);
            }
            $renamed = null;
            try {
                $renamed = $this->renamed($taskRunFile, $realPath, $newPath)->log($this->resultHandler, __METHOD__);
            } finally {
                // A step that threw short of the new name leaves no entry for the undo to list.
                if ($renamed === null && ($aheadWritten ? $this->takeBackUnlessMade($resultRecorder, $realPath, $newPath) : RenameMoveList::dropLastUnlessMade($resultRecorder, $newPath))) {
                    RenameMoveList::settleSidecars($resultRecorder, $written, [], $newPath);
                    $renumberRun?->stayed();
                }
            }
            if ($renamed->isFailure()) {
                $aheadWritten ? RenameMoveList::takeBack($resultRecorder, $realPath, $newPath) : RenameMoveList::dropLast($resultRecorder);
                RenameMoveList::settleSidecars($resultRecorder, $written, [], $newPath);
                $renumberRun?->stayed();
                $this->sidecarFiles->settle($owed->getValue());
                return Result::fileSystemFailure(
                    'Could not rename the file',
                )->withCause($renamed)->withCategory($logCategory);
            }

            $this->logger->info('Renamed ' . LogText::path($realPath) . ' to ' . LogText::name($newName), $logCategory);
            if ($plan->undoOf > 0) {
                $this->shortenedNames->putBack($realPath, $newPath)->log($this->resultHandler, __METHOD__);
            }
            // An undo puts every version back, so they go together as the run it undoes took them.
            $renumberRun?->moved($realPath, $newPath, $fileId);
            $this->folderListing?->moved($realPath, $newPath);
            $this->noteMoved($realPath, $newPath);

            $this->landedChanges[] = ['kind' => 'file', 'oldPath' => $realPath, 'newPath' => $newPath];

            $builder = (new ProcessOutcomeBuilder())->markChanged();
            if ($markNeedsUpdate) {
                $builder->markNeedsUpdate();
            }
            $builder->withOutput(new OutputFile($newPath, OutputKind::Move, plexPlaces: $entry->plexPlaces));

            // Each sidecar's move names its video's new path, so Undo moves it back with the video. The list
            // holds the ones written with the video's move already, less those that did not move.
            $landed = $folder === dirname($realPath) && !array_any($sidecars, static fn(SidecarMove $move): bool => $move->isFolder) ? $this->sidecarFiles->move($sidecars) : $this->followingSidecars->move($sidecars);
            if ($folder !== dirname($realPath)) {
                $this->fileTransfer->removeCreatedFolders($this->leftFolders($plan, dirname($realPath)));
            }
            foreach (RenameMoveList::settleSidecars($resultRecorder, $written, $landed, $newPath) as $move) {
                RenameMoveList::recordSidecar($resultRecorder, $move->oldPath, $move->newPath, $newPath);
            }
            foreach ($landed as $move) {
                $this->logger->info('Renamed sidecar ' . LogText::path($move->oldPath) . ' to ' . LogText::name(basename($move->newPath)), $logCategory);
                $this->folderListing?->moved($move->oldPath, $move->newPath);
                $this->noteMoved($move->oldPath, $move->newPath);
                array_map($builder->withOutput(...), OutputFile::movedSidecars([$move]));
            }
            $this->sidecarFiles->followed($owed->getValue());
            $failed = array_values(array_filter($sidecars, static fn(SidecarMove $move): bool => !in_array($move, $landed, true)));
            $report = $this->reportOf($plan, $named, $presetName);
            if (($plexmatch['foreign'] ?? false) && !isset($this->foreignPlexmatch[$titlePath])) {
                $this->foreignPlexmatch[$titlePath] = true;
                $report = $report->withDetail(FileReportDetail::text(basename($titlePath) . ': ' . RenameReport::FOREIGN_PLEXMATCH));
            }

            return Result::successWithObject(
                $builder
                    ->report($this->withSidecars(
                        $report,
                        $landed,
                        $failed,
                    ))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * What a dry run says of a file it would rename.
     *
     * @return Result<ProcessOutcome>
     */
    private function wouldRename(RenamePlan $plan, PreparedRename $named, string $presetName, string $logCategory): Result
    {
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markWouldChange()
                ->report($this->withSidecars($this->reportOf($plan, $named, $presetName), $named->sidecars, []))
                ->build(),
            'Dry run: would rename to ' . LogText::name($named->newName),
            LogLevel::Verbose,
        )->withCategory($logCategory);
    }

    /** The report of one file's new name, with the name it was shortened from. */
    private function reportOf(RenamePlan $plan, PreparedRename $named, string $presetName): FileReport
    {
        return ShortenedNameReport::withShortened(
            $this->renameReport($plan, $named->template, $presetName, $named->newName, $named->skippedEdits, $named->onlyMoves()),
            $named->requestedName,
            $named->newName,
            $named->longNames,
        );
    }

    /**
     * Why an undo of a rename to an episode order leaves the file as it is, or null when it may put it
     * back. It takes the series for the run before its first rename there.
     *
     * @return Result<ProcessOutcome>|null
     */
    private function renumberStop(?EpisodeRenameRun $renumberRun, RenameEntry $entry): ?Result
    {
        if ($this->renumberProblem !== null) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_SAVED)->withDetail(FileReportDetail::text($this->renumberProblem)));
        }
        if (isset($this->renumberKept[$entry->path])) {
            return ItemResult::skipped(TaskSkip::of(self::NUMBER_TAKEN, number: $this->renumberKept[$entry->path]));
        }
        $titlePath = $renumberRun === null ? '' : $this->titlePathResolver->getTitlePath($entry->path);
        if ($titlePath === '' || $renumberRun === null) {
            return null;
        }
        if (!$renumberRun->holds($titlePath)) {
            return ItemResult::skipped(TaskSkip::of(self::CHANGED));
        }
        $turn = $renumberRun->turn($titlePath);
        if (!$turn->isFailure()) {
            return null;
        }
        $why = FileReportDetail::text(ReaderMessage::of($turn));

        return ItemResult::skipped($turn->isRuntimeFailure() ? TaskSkip::of(self::BUSY)->withDetail($why) : TaskSkip::of(self::NOT_READ_AGAIN)->withDetail($why));
    }

    /**
     * A file the database did not answer about is not renamed, because the move list would record it as
     * a file with no item, and the stop recovery would read it so.
     *
     * @param Result<mixed> $item
     * @return Result<ProcessOutcome>
     */
    private static function itemNotRead(Result $item, string $logCategory): Result
    {
        return Result::databaseFailure('The database did not answer about this file, so it was not renamed.')
            ->withFailureReason(MessageAudience::Reader)->withCause($item)->withCategory($logCategory);
    }

    /**
     * The name the plan gives the file, with the subtitles and other files that follow it, before any
     * name is asked for on the disk, or what the file reports when the plan gives it none.
     *
     * @return PreparedRename|Result<ProcessOutcome>
     */
    private function named(RenamePlan $plan, RenameEntry $entry, string $realPath, string $logCategory): PreparedRename|Result
    {
        if ($plan->undoOf > 0 && (!PathNormalizer::equalsOnDisk($realPath, $entry->path) || !is_file(WindowsLongPath::forPhp($realPath)))) {
            $this->logger->warning('Undo found no file at ' . LogText::path($entry->path), $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::UNDO_MOVED_REASON))->withCategory($logCategory);
        }
        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            $this->logger->warning('Source not found on disk: ' . LogText::path($realPath), $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::SOURCE_MISSING))->withCategory($logCategory);
        }

        // A template names the file from its title's data, which a search match nobody confirmed
        // must not reach. The log line carries where to confirm it. See SearchMatchHold.
        $held = $plan->mode === RenamePlan::MODE_TEMPLATE ? $this->searchMatchFileSkip($this->searchMatchHolds, $entry->mediaFileId) : null;
        if ($held !== null) {
            return ItemResult::skipped($held)->withCategory($logCategory);
        }

        $resolved = $this->resolveNewName($plan, $entry, $realPath);
        if ($resolved['error'] !== null) {
            return Result::invalidArgumentFailure("Could not plan the new filename\n" . $resolved['error'], LogLevel::Error)->withCategory($logCategory);
        }
        if ($resolved['skip'] !== null) {
            return ItemResult::skippedReason($resolved['skip'])->withCategory($logCategory);
        }
        if ($resolved['skippedEdits'] !== []) {
            $this->logger->verbose($this->skippedEditsMessage($resolved['skippedEdits'], $realPath), $logCategory);
        }
        $newName = $resolved['name'] ?? '';
        if ($newName === '' || PathNormalizer::holdsASeparator($newName) || $newName === '.' || $newName === '..') {
            $this->logger->warning('Invalid computed name for ' . LogText::path($realPath) . ': ' . LogText::name($newName), $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::INVALID_NAME))->withCategory($logCategory);
        }
        if (RenameTargetName::leavesNoName($newName, basename($realPath))) {
            $this->logger->warning('Computed name has no stem for ' . LogText::path($realPath) . ': ' . LogText::name($newName), $logCategory);
            return ItemResult::skippedReason(TaskSkip::of(self::NO_NAME))->withCategory($logCategory);
        }

        // A name that is not UTF-8 is shown with U+FFFD, so a list that sends that back leaves the name as it is.
        if ($newName === VisibleText::validUtf8(basename($realPath))) {
            $newName = basename($realPath);
        }

        // Joined with `/` on every platform, the separator a stored path carries.
        $folder = $entry->newFolder !== '' ? $entry->newFolder : dirname($realPath);
        $override = LongNamesTaskOption::override($this->taskRunOptions);

        // Bytes rather than equalsOnDisk(), which case-folds on Windows. A name that differs
        // only in letter case is a rename on every filesystem, as the dialog previews it.
        if ($newName === basename($realPath) && $folder === dirname($realPath)) {
            return self::alreadyNamed($newName, 'the new name equals the current name', $logCategory);
        }
        $sidecarsResult = $this->sidecarMoves($plan, $entry, $realPath, $newName, $logCategory);
        if ($sidecarsResult->isFailure()) {
            return Result::fileSystemFailure('Could not plan the sidecar names')->withCause($sidecarsResult)->withCategory($logCategory);
        }
        $named = new PreparedRename($realPath, $entry, $folder, $newName, $newName, $sidecarsResult->getValue(), $resolved['skippedEdits'], $this->itemTemplate, $override);
        // An undo puts back the exact earlier names, and a name past the limit of its folder stays
        // shorter, with the video and every file beside it, so they keep their pair of names.
        if ($plan->undoOf > 0) {
            foreach ([$named->newPath(), ...array_map(static fn(SidecarMove $move): string => $move->newPath, $named->sidecars)] as $earlier) {
                $refusal = LongNamePolicy::exactNameRefusal($earlier);
                if ($refusal !== '') {
                    return ItemResult::skipped(TaskSkip::of(self::UNDO_NAME_TOO_LONG)->withDetail(FileReportDetail::text($refusal)), 'Skipped: ' . $refusal, LogLevel::Info)->withCategory($logCategory);
                }
            }
        }
        $fitted = $this->fittedName($plan, $realPath, $newName, $override);
        if ($fitted->isFailure()) {
            return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($fitted->getMessage())), 'Skipped: ' . $fitted->getMessage(), LogLevel::Info)->withCategory($logCategory);
        }
        if ($fitted->getValue() === $newName) {
            return $named;
        }
        if ($fitted->getValue() === basename($realPath) && $folder === dirname($realPath)) {
            return self::alreadyNamed($fitted->getValue(), 'the fitted name equals the current name', $logCategory);
        }

        return $named->to($newName, $fitted->getValue(), self::retargeted($named->sidecars, basename($realPath), $fitted->getValue()));
    }

    /** @return Result<ProcessOutcome> */
    private static function alreadyNamed(string $name, string $why, string $logCategory): Result
    {
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())->markEvaluated()->report(FileReport::summary('Already named ' . $name))->build(),
            'No change: ' . $why . '.',
            LogLevel::Debug,
        )->withCategory($logCategory);
    }

    /**
     * The folders an undo removes when the file leaves `$folder` and they hold nothing: the folder
     * and every folder above it that the undone run made, when the plan names the folders that run
     * made, and otherwise the folder itself, as the undo of a rename to an episode order removes a
     * season folder it empties.
     *
     * @return list<string>
     */
    private function leftFolders(RenamePlan $plan, string $folder): array
    {
        if ($plan->madeFolders === null) {
            return [$folder];
        }
        $left = [];
        foreach ($plan->madeFolders as $made) {
            if (PathNormalizer::equalsOnDisk($made, $folder) || PathNormalizer::isAncestorOrEqualOnDisk($made, $folder)) {
                $left[] = $made;
            }
        }

        return $left;
    }

    /**
     * Renames the file in its own folder, or moves it where an undo puts it back in another one.
     *
     * The first is rename() rather than move(). The new name is in the file's own directory, so a
     * cross-device answer means the path was computed somewhere it was never meant to go. That is
     * a defect to surface rather than a copy to fall back on.
     *
     * @return Result<mixed>
     */
    private function renamed(TaskRunFile $taskRunFile, string $realPath, string $newPath): Result
    {
        if (dirname($newPath) === dirname($realPath)) {
            return $this->fileTransfer->rename($realPath, $newPath);
        }
        $created = $this->fileTransfer->createDirectory(dirname($newPath))->log($this->resultHandler, __METHOD__);

        return $created->isFailure()
            ? $created
            : $this->fileTransfer->move($realPath, $newPath, $this->transferOptions('undo-rename', $taskRunFile->getRealPath(), preserveMtime: true));
    }

    /**
     * The sidecar moves that follow this file to `$newName`: the ones an undo entry names,
     * else the ones the folder holds now when the plan renames sidecars and the file is a video.
     *
     * An undo also takes back the sidecars the undone job's list names for this video now and the
     * entry does not, because the run of a task that writes files moves the sidecars a stopped run
     * left at the video's old name before it renames anything, see
     * {@see \App\Tasks\Batch\Processors\StoppedSidecarMoves}, and adds them to that list after Undo
     * read it to launch this run.
     *
     * @return Result<list<SidecarMove>>
     */
    private function sidecarMoves(RenamePlan $plan, RenameEntry $entry, string $realPath, string $newName, string $logCategory): Result
    {
        $named = $entry->sidecars;
        if ($plan->undoOf > 0) {
            $videoFolder = $entry->newFolder !== '' ? $entry->newFolder : dirname($realPath);
            $listed = array_column($named ?? [], 'path');
            foreach (RenameMoveList::sidecarsOf($this->getResultRecorder(), $plan->undoOf, $entry->path) as $move) {
                // A sidecar the list names that is not at its new name now went back or on already.
                if (!in_array($move['new_path'], $listed, true) && (file_exists(WindowsLongPath::forPhp($move['new_path'])) || is_link(WindowsLongPath::forPhp($move['new_path'])))) {
                    $named[] = RenameMoveList::undoSidecar($move['old_path'], $move['new_path'], $videoFolder) + ['subfolder' => ''];
                    $listed[] = $move['new_path'];
                }
            }
        }
        if ($named !== null) {
            $moves = [];
            foreach ($named as $sidecar) {
                $isFolder = SidecarFiles::isOwnFolder($realPath, $sidecar['path']);
                if (!$isFolder && !is_file(WindowsLongPath::forPhp($sidecar['path']))) {
                    $this->logger->warning('Undo found no sidecar at ' . LogText::path($sidecar['path']), $logCategory);
                    continue;
                }
                $newPath = ($entry->newFolder !== '' ? $entry->newFolder : dirname($realPath)) . ($sidecar['subfolder'] !== '' ? '/' . $sidecar['subfolder'] : '') . '/' . $sidecar['new_name'];
                if ($newPath !== $sidecar['path']) {
                    $moves[] = new SidecarMove($sidecar['path'], $newPath, $isFolder);
                }
            }

            return Result::successWithArray($moves, count($moves) . ' sidecars go back.', LogLevel::Debug);
        }
        if (!$plan->renameSidecars || $plan->undoOf > 0) {
            return Result::successWithArray([], 'The plan renames no sidecars.', LogLevel::Debug);
        }
        $this->listFoldersFor($plan);

        return $this->sidecarFiles->plan($realPath, $newName, $this->heldKeys, $this->folderListing)->log($this->resultHandler, __METHOD__);
    }

    /** Begins a listing of the folders this plan renames files in, because the plan before had one of its own. */
    private function listFoldersFor(RenamePlan $plan): void
    {
        if ($this->heldPlan !== $plan) {
            $this->heldPlan = $plan;
            $this->heldKeys = SidecarFiles::heldKeys([...$plan->targetPaths(), ...$plan->heldPaths]);
            $this->folderListing = new SidecarFolderListing();
        }
    }

    /**
     * The moves with each new name taken from the video's name `$newVideoName` instead.
     *
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    private static function retargeted(array $moves, string $videoName, string $newVideoName): array
    {
        return array_map(
            static fn(SidecarMove $move): SidecarMove => new SidecarMove(
                $move->oldPath,
                dirname($move->oldPath) . '/' . SidecarFiles::targetName(basename($move->oldPath), $videoName, $newVideoName),
            ),
            $moves,
        );
    }

    /**
     * The first move whose new name another file holds, or null.
     *
     * @param list<SidecarMove> $moves
     */
    private function takenSidecar(array $moves): ?SidecarMove
    {
        foreach ($moves as $move) {
            if ($this->sidecarFiles->isTaken($move)) {
                return $move;
            }
        }

        return null;
    }

    /**
     * The report with the sidecars that moved, or would move in a dry run, and the ones that
     * failed, each tag naming the old name on hover.
     *
     * @param list<SidecarMove> $moved
     * @param list<SidecarMove> $failed
     */
    private function withSidecars(FileReport $report, array $moved, array $failed): FileReport
    {
        if ($moved !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Sidecars', self::sidecarTags($moved), FileReportTagTone::Changed));
        }
        if ($failed !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Sidecars not renamed', self::sidecarTags($failed), FileReportTagTone::Kept));
        }

        return $report;
    }

    /**
     * One tag per sidecar, its new name with its old name on hover.
     *
     * @param list<SidecarMove> $moves
     * @return list<array{text: string, title: string}>
     */
    private static function sidecarTags(array $moves): array
    {
        $tags = [];
        foreach ($moves as $move) {
            $tags[] = ['text' => SidecarFiles::shownName($move), 'title' => 'From ' . SidecarFiles::shownName($move, old: true)];
        }

        return $tags;
    }

    /**
     * What produced the new name, for the task monitor: the name typed for this file, the
     * rename rules, or the template and the Then rules that follow it, and the direct edits
     * that did not fit this file.
     *
     * @param array{template: string, label: string}|null $template
     * @param list<int> $skippedEdits
     */
    private function renameReport(RenamePlan $plan, ?array $template, string $presetName, string $newName, array $skippedEdits, bool $movedOnly = false): FileReport
    {
        $dryRun = $this->runOptions->isDryRun();
        // An undo that brings a file back to its folder under the name it kept, as the undo of Move
        // Episodes into Season Folders does, says it moved it.
        if ($plan->undoOf > 0 && $movedOnly) {
            return FileReport::summary(($dryRun ? 'Would move' : 'Moved') . ' back to the folder before task #' . $plan->undoOf);
        }
        $verb = $dryRun ? 'Would rename' : 'Renamed';
        $report = match ($plan->mode) {
            RenamePlan::MODE_TEMPLATE => FileReport::summary($verb . ' from a template')->withDetail(match (true) {
                $presetName !== ''                                       => FileReportDetail::tags('Template preset', [['text' => $presetName, 'title' => $plan->template]], FileReportTagTone::Fact),
                $template !== null && $template['label'] !== ''           => FileReportDetail::tags('Naming format', [['text' => $template['label'], 'title' => $template['template']]], FileReportTagTone::Fact),
                default                                                  => FileReportDetail::tags('Template', [['text' => $plan->template]], FileReportTagTone::Fact),
            }),
            RenamePlan::MODE_RULES => FileReport::summary($verb . ' by rename rules'),
            RenamePlan::MODE_EDIT => FileReport::summary($verb . ' by direct edits'),
            default                => FileReport::summary($verb . ($plan->undoOf > 0 ? ' back to the name before task #' . $plan->undoOf : ' to the entered name')),
        };

        $rules = $plan->rules === null ? [] : RenameReport::ruleTags($plan->rules);
        if ($rules !== []) {
            $report = $report->withDetail(
                FileReportDetail::tags($plan->mode === RenamePlan::MODE_TEMPLATE ? 'Then' : 'Rules', $rules, FileReportTagTone::Fact),
            );
        }
        if ($skippedEdits !== []) {
            $report = $report->withDetail(FileReportDetail::tags(
                'Skipped edits',
                array_map(static fn(int $number): array => ['text' => 'Edit ' . $number], $skippedEdits),
                FileReportTagTone::Kept,
            ));
        }

        return RenameReport::withNewName($report, $dryRun, $newName);
    }

    /**
     * The log line naming the edits that do not fit a file, in the preview's singular for one.
     *
     * @param non-empty-list<int> $skippedEdits
     */
    private function skippedEditsMessage(array $skippedEdits, string $realPath): string
    {
        $subject = count($skippedEdits) === 1 ? 'Edit ' . $skippedEdits[0] . ' does' : 'Edits ' . implode(', ', $skippedEdits) . ' do';

        return $subject . ' not fit ' . $realPath . ', and the others apply.';
    }

    /**
     * The first unused numbered basename in the source directory, fitted by `$fit`, whose
     * sidecar names `$sidecarsFree` also accepts, after the numbered name it was fitted from.
     * A numbered name `$fit` refuses is the failure.
     *
     * `$fit` is given the end of the numbered name from the number on, which it keeps, so a
     * name that is too long is shortened in its title and each number gives another name. A
     * fitted name that comes back a second time is taken, as it was the first time, so no
     * later number can be free, and that is the failure too rather than a loop without end.
     *
     * @param \Closure(string): bool $sidecarsFree
     * @param \Closure(string, string): Result<string> $fit
     * @return Result<array{0: string, 1: string}>
     */
    private function numberedName(string $name, string $directory, bool $preserveSubtitleTags, \Closure $sidecarsFree, \Closure $fit): Result
    {
        $tried = [];
        for ($number = 1; ; ++$number) {
            $numbered = $this->subtitleRenamePolicy->numbered($name, $number, $preserveSubtitleTags);
            $fitted = $fit($numbered, $this->subtitleRenamePolicy->numberedEnd($name, $number, $preserveSubtitleTags));
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $candidate = $fitted->getValue();
            if (isset($tried[$candidate])) {
                return Result::fileSystemFailure(
                    "No numbered name fits. Shortening the name removes the number, and another file has the shortened name.\n" . $candidate,
                    LogLevel::Info,
                );
            }
            $tried[$candidate] = true;
            $path = $directory . '/' . $candidate;
            if (!file_exists(WindowsLongPath::forPhp($path)) && !is_link(WindowsLongPath::forPhp($path)) && $sidecarsFree($candidate)) {
                return Result::successWithArray([$numbered, $candidate], 'Numbered ' . $candidate . '.', LogLevel::Debug);
            }
        }
    }

    /**
     * The name the file is written under when the plan asks for `$newName`: fitted under the
     * run's Long Name Handling option, or exactly as asked for an undo, which restores names
     * exactly. A numbered name passes its end from the number on as `$keptEnd`, which the
     * fitting keeps.
     *
     * @return Result<string>
     */
    private function fittedName(RenamePlan $plan, string $realPath, string $newName, ?LongNameMode $override, ?string $keptEnd = null): Result
    {
        if ($plan->undoOf > 0) {
            return Result::successWithString($newName, 'An undo restores the name exactly.', LogLevel::Debug);
        }

        $fitted = $this->renamedNameFitter
            ->fit($realPath, dirname($realPath) . '/' . $newName, $plan->renameSidecars, $override, $this->folderListing, $keptEnd, $plan->mode === RenamePlan::MODE_TEMPLATE ? $this->itemTitles : null)
            ->log($this->resultHandler, __METHOD__);

        return $fitted->isFailure() ? $fitted : Result::successWithString(basename($fitted->getValue()), $fitted->getMessage(), LogLevel::Debug);
    }

    /**
     * The target basename after the plan's direct edits, or a skip, or a plan-shape error.
     *
     * Edit mode replays on the file's current name. An edit that does not fit this
     * file is listed in `skippedEdits`, and edits that empty the name skip the file.
     *
     * @return array{name: ?string, skip: ?TaskSkip, error: ?string, skippedEdits: list<int>}
     */
    private function resolveNewName(RenamePlan $plan, RenameEntry $entry, string $realPath): array
    {
        $resolved = $this->resolveModeName($plan, $entry, $realPath);
        $name = $resolved['name'];
        if ($name === null || $resolved['skip'] !== null || $resolved['error'] !== null || $plan->mode !== RenamePlan::MODE_EDIT) {
            return [...$resolved, 'skippedEdits' => []];
        }

        $edited = $this->renameEditEngine->apply($name, $plan->edits, $plan->preserveSubtitleTags);
        if ($edited['empty']) {
            return ['name' => null, 'skip' => TaskSkip::of(self::EDITS_EMPTY), 'error' => null, 'skippedEdits' => []];
        }

        return ['name' => $edited['name'], 'skip' => null, 'error' => null, 'skippedEdits' => $edited['skipped']];
    }

    /**
     * The basename the plan's mode produces, or a skip, or a plan-shape error.
     *
     * Explicit mode uses the entry's `new_name`. Rules mode recomputes from the on-disk
     * name. Template mode renders the plan template once the contexts for the whole plan
     * have been loaded, then applies optional Then-row rules to the stem plus the original
     * extension.
     *
     * @return array{name: ?string, skip: ?TaskSkip, error: ?string}
     */
    private function resolveModeName(RenamePlan $plan, RenameEntry $entry, string $realPath): array
    {
        if ($plan->mode === RenamePlan::MODE_EXPLICIT) {
            return ['name' => $this->subtitleRenamePolicy->restore($entry->newName ?? '', basename($realPath), $plan->preserveSubtitleTags), 'skip' => null, 'error' => null];
        }

        if ($plan->mode === RenamePlan::MODE_TEMPLATE) {
            return $this->resolveTemplateName($plan, $entry, $realPath);
        }

        if ($plan->mode === RenamePlan::MODE_EDIT) {
            return ['name' => basename($realPath), 'skip' => null, 'error' => null];
        }

        if ($plan->rules === null) {
            return ['name' => null, 'skip' => null, 'error' => 'Rules mode is missing its rule set.'];
        }

        return [
            'name'  => $this->subtitleRenamePolicy->computeName(basename($realPath), $plan->rules, $entry->index, $plan->preserveSubtitleTags),
            'skip'  => null,
            'error' => null,
        ];
    }

    /**
     * @return array{name: ?string, skip: ?TaskSkip, error: ?string}
     */
    private function resolveTemplateName(RenamePlan $plan, RenameEntry $entry, string $realPath): array
    {
        $this->itemTemplate = null;
        $this->itemTitles = null;
        $this->ensureTemplateContexts($plan);
        if ($this->templateContextsFailed) {
            return ['name' => null, 'skip' => TaskSkip::of(self::NO_TEMPLATE_CONTEXT), 'error' => null];
        }
        // The loader returns only the ids it found. An id it did not find has no library
        // record behind it, so every token would render empty and the name would be the
        // bare extension.
        $context = $this->templateContexts[$entry->mediaFileId] ?? null;
        if ($context === null) {
            return ['name' => null, 'skip' => TaskSkip::of(self::NO_LIBRARY_RECORD), 'error' => null];
        }

        $template = $plan->templateFor($entry, $context);
        if ($template === null) {
            return ['name' => null, 'skip' => TaskSkip::of(self::NO_NAMING_FORMAT), 'error' => null];
        }
        $this->itemTemplate = $template;
        $this->itemTitles = $context->episodeTitles;
        $render = FilenameTemplateEngine::render($template['template'], $context);
        if ($render->isSkip()) {
            return ['name' => null, 'skip' => self::templateSkip($render->skipReason ?? ''), 'error' => null];
        }

        $stem = $render->stem ?? '';
        $filename = basename($realPath);
        $dot = strrpos($filename, '.');
        $extension = ($dot !== false && $dot > 0) ? substr($filename, $dot) : '';
        $name = $this->subtitleRenamePolicy->restore($stem . $extension, $filename, $plan->preserveSubtitleTags);
        if ($plan->rules !== null) {
            $name = $this->subtitleRenamePolicy->computeName($name, $plan->rules, $entry->index, $plan->preserveSubtitleTags);
        }

        return ['name' => $name, 'skip' => null, 'error' => null];
    }

    /**
     * The declared reason for the sentence the template engine gives, which the rename
     * preview shows as it is. A sentence this does not know keeps its words as a detail.
     */
    private static function templateSkip(string $reason): TaskSkip
    {
        $sentence = rtrim($reason, '.');
        if (preg_match('/^(\w+(?: \w+)?) is missing$/', $sentence, $missing) === 1) {
            return TaskSkip::of(self::MISSING_VALUE, field: $missing[1]);
        }

        return match ($sentence) {
            "A disc's own files keep their names"           => TaskSkip::of(self::DISC_MEMBER),
            'An extra keeps its own name'                   => TaskSkip::of(self::EXTRA),
            'Each part of a multi-part film keeps its name' => TaskSkip::of(self::FILM_PART),
            'Each part of an episode in parts keeps its name' => TaskSkip::of(self::EPISODE_PART),
            'This template includes a file path'            => TaskSkip::of(self::TEMPLATE_HAS_PATH),
            'This template includes a JSON document'        => TaskSkip::of(self::TEMPLATE_HAS_JSON),
            'This template includes a calculated field'     => TaskSkip::of(self::TEMPLATE_HAS_CALCULATED),
            'This template cannot name a range of episodes without an E or x right before {episode}' => TaskSkip::of(self::MULTI_EPISODE)
                ->withDetail(FileReportDetail::text('Put E or x right before {episode}, as in S{season:00}E{episode:00}.')),
            "The file's episodes are not numbered in a row" => TaskSkip::of(self::EPISODES_NOT_IN_A_ROW),
            "The file's absolute numbers are not in a row"  => TaskSkip::of(self::ABSOLUTE_NOT_IN_A_ROW),
            self::FIRST_AIR_DATE_ALONE                      => TaskSkip::of(self::FIRST_AIR_DATE_ALONE),
            'No metadata resolved for this file'            => TaskSkip::of(self::NO_METADATA),
            'The template renders an empty name'            => TaskSkip::of(self::EMPTY_RENDER),
            default                                         => TaskSkip::of(self::TEMPLATE_GIVES_NO_NAME)->withDetail(FileReportDetail::text($reason)),
        };
    }

    /**
     * Reads the values of one file again right before its rename and keeps them, and says whether they
     * are others than its name was made from. The run reads the values of all its files at its first one,
     * and a sync with Sonarr can put a later file on another episode while the run works or waits for the
     * file, so the name would be that of the episode the file left. A file whose values cannot be read
     * now has changed too, and is then skipped for having none.
     */
    private function templateContextChanged(RenamePlan $plan, RenameEntry $entry): bool
    {
        $used = $this->templateContexts[$entry->mediaFileId] ?? null;
        $loaded = $this->templateContextLoader->load([$entry->mediaFileId], FilenameTemplate::parse($plan->templatesText())->fieldKeys())->log($this->resultHandler, __METHOD__);
        $now = $loaded->isSuccess() ? $loaded->getValue()[$entry->mediaFileId] ?? null : null;
        if ($now === null) {
            unset($this->templateContexts[$entry->mediaFileId]);

            return true;
        }
        $this->templateContexts[$entry->mediaFileId] = $now;

        return $used === null || $used->toArray() !== $now->toArray();
    }

    /**
     * Load the whole plan's contexts once, on the first file that needs them, with only the
     * library fields the template names.
     */
    private function ensureTemplateContexts(RenamePlan $plan): void
    {
        if ($this->loadedPlan === $plan) {
            return;
        }
        $this->loadedPlan = $plan;
        $ids = array_map(static fn(RenameEntry $entry): int => $entry->mediaFileId, $plan->entries());
        $loaded = $this->templateContextLoader->load($ids, FilenameTemplate::parse($plan->templatesText())->fieldKeys())->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            $this->templateContexts = [];
            $this->templateContextsFailed = true;

            return;
        }
        $this->templateContexts = $loaded->getValue();
        $this->templateContextsFailed = false;
    }
}
