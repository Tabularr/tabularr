<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\EpisodeNumberRewriter;
use App\Library\Rename\HeldSidecars;
use App\Library\Rename\NameTradeEnd;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\NameTrades;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\RenameTurns;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\ShortenedNameReport;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\User\Manage\MovedAlong;

/**
 * Renames the files of one Sonarr series or Radarr movie to the names it suggests.
 *
 * `beforeBatch()` works per title: it optionally rescans and waits, then plans each file's
 * new name. `processItem()` renames one file under its mutation claim. With no adjustment
 * on, Sonarr or Radarr renames the file through `RenameFiles` and the task waits for it.
 * With any adjustment on, the app renames the file and rescans the title once afterwards, and
 * so it does for a file with a part ending, whose ending Sonarr leaves out of its names, and for
 * a part Sonarr does not manage, named from the part beside it, see {@see MediaManagerPartEndings}.
 * Each rename is a `Move` outcome that needs an update, so the run's title completion tells
 * the media servers. Sidecars Sonarr or Radarr left behind follow the video. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 *
 * A task that fits long names has each suggested name fitted through
 * {@see RenamedNameFitter}. A name the fit shortens is written by the app, as an adjusted one
 * is, and a name it refuses skips the file.
 *
 * Sonarr and Radarr give a file no name that another file has, and say nothing of it. So every new
 * name is worked out before the first rename, a file that gives a name up is renamed before the file
 * that takes it, and files that trade names in a ring do so through {@see NameTrades}. A file whose
 * new name still belongs to another file when its turn comes is skipped without asking.
 */
abstract class AbstractMediaManagerRename extends AbstractBatchProcessor implements CarriesSidecarsInterface
{
    #[SkipReason(when: 'No Sonarr or Radarr connection has a root folder over the title, or the one that does has no title at its folder. Its answer follows the reason.', blocked: true)]
    private const string NO_TITLE = 'No media manager title could be resolved';

    #[SkipReason(when: 'The title belongs to Lidarr. Lidarr suggests file names too, but Tabularr renames files only through Sonarr and Radarr.', blocked: true)]
    private const string NO_SUGGESTIONS = 'Tabularr renames files through Sonarr and Radarr, not {manager}';

    #[SkipReason(when: 'The rescan before the rename gives no answer before the wait ends, or ends in an error, which follows the reason.', blocked: true)]
    private const string RESCAN_UNFINISHED = 'The rescan did not finish';

    #[SkipReason(when: 'Sonarr or Radarr cannot give its rename preview for the title, or a file\'s size differs from the one it stores, so its names may be stale. The cause follows the reason.', blocked: true)]
    private const string NO_SUGGESTED_NAMES = 'Could not read the suggested file names';

    #[SkipReason(when: '*Rename Temporary Episode Titles* only: the file name carries none of the *Placeholder Episode Titles* as a word of its own.')]
    private const string NOT_TEMPORARY = 'The file name has no temporary episode title';

    #[SkipReason(when: 'The title\'s folder resolves to no media manager title, as when the file sits directly in a library root.', blocked: true)]
    private const string NO_MEDIA_MANAGER = 'No media manager owns this title';

    #[SkipReason(when: 'Sonarr or Radarr suggests no new name for the file, because the name it has is the one its file naming format gives. The file is left as it is, with nothing to do.')]
    private const string ALREADY_NAMED = "{manager}'s file naming format already matches this file";

    #[SkipReason(when: 'Sonarr or Radarr lists audio or subtitle languages for the file that differ from the file\'s own, so the name it suggests is out of date. The details follow the reason.', blocked: true)]
    private const string STALE_NAME = 'The suggested name is out of date';

    #[SkipReason(when: 'Sonarr or Radarr suggests a path that is not inside the title folder, such as one that climbs out with `..` or names a drive, so the file keeps its name. The suggestion follows the reason.', blocked: true)]
    private const string LEAVES_TITLE_FOLDER = 'The suggested name leaves the title folder';

    #[SkipReason(when: 'The suggested name is longer than the folder allows, and *Long Name Handling* is set to refuse it or its title cannot be cut short enough. The limit follows the reason.', blocked: true)]
    private const string TOO_LONG = 'The new name is too long';

    #[SkipReason(when: 'The name the file has is the one the suggestion becomes once it is shortened.')]
    private const string ALREADY_SHORTENED = 'The file already has the shortened name {manager} suggests';

    #[SkipReason(when: 'Sonarr or Radarr gives no answer to the rename before the wait ends. It may still rename the file. Files of one run that trade names with each other keep their names when the trade could not be made, and the cause follows the reason.', blocked: true)]
    private const string RENAME_UNFINISHED = 'The rename did not finish';

    #[SkipReason(when: 'Another file has the new name and keeps it, as a copy that Sonarr or Radarr does not manage does, so Sonarr or Radarr is not asked, because it gives no file a name that another file has. Files of one run that trade names with each other are renamed.', blocked: true)]
    private const string NAME_TAKEN = 'Another file is named {name}, so both files keep their names';

    private ?MediaManagerTitle $title = null;
    private ?MediaManagerFileRenamer $renamer = null;
    private string $titlePath = '';
    private ?TaskSkip $titleSkipReport = null;

    /** @var array<string, MediaManagerFileRename> */
    private array $plan = [];

    /** @var array<string, PlannedMediaManagerRename> What the run does with each file of the plan, by path. */
    private array $planned = [];

    /** @var array<string, non-empty-list<string>> The ring of files a file trades names in, by path. */
    private array $rings = [];

    /** @var array<string, Result<ProcessOutcome>> What became of each file of a ring that traded names, by path. */
    private array $traded = [];

    /** @var list<string> The files of {@see renumberedOf()}, until what is beside them waits. */
    private array $renumbered = [];

    /** @var Result<ProcessOutcome|null>|null Why those files keep their names, once one of them could not be claimed. */
    private ?Result $notClaimed = null;

    /** @var array<string, array{int, int, int}> Each file that waited beside a video and has its new name, by path, with its inode, size, and time. */
    private array $placedBeside = [];

    /** Whether Sonarr or Radarr may still rename a video of the batch, whose files then go on waiting. */
    private bool $mayStillRename = false;

    /** The files beside the batch's videos that wait until each video has its name, from {@see holdSidecars()}. */
    private ?HeldSidecars $held = null;

    /**
     * The names a dry run's renames would free, by key, with true, and those they would take, with
     * false, because a dry run moves nothing.
     *
     * @var array<string, bool>
     */
    private array $dryNames = [];

    private bool $renamedAny = false;
    private bool $adjustedAny = false;

    public function __construct(
        Config                                    $config,
        LoggerInterface                           $logger,
        ResultHandler                             $resultHandler,
        private readonly TitlePathResolver        $titlePathResolver,
        private readonly MediaManagerTitles       $titles,
        private readonly MediaManagerFileRenamers $renamers,
        private readonly SidecarFiles             $sidecarFiles,
        private readonly FileTransfer             $fileTransfer,
        private readonly RemoteRenameWait         $remoteRenameWait,
        private readonly RenamedNameFitter        $renamedNameFitter,
        private readonly StoppedMoveLibraryRows   $libraryRows,
        private readonly NameTrades               $nameTrades,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Whether the run asks Sonarr or Radarr to rescan the title before reading its suggestions. */
    abstract protected function rescanFirst(): bool;

    /** The changes the run makes to each suggested name. */
    abstract protected function adjustments(): MediaManagerRenameAdjustments;

    /** Whether each suggested name is fitted to the Long Name Handling mode before it is written. */
    protected function fitsLongNames(): bool
    {
        return false;
    }

    /** The mode the run's own option chose, or null when the setting decides. */
    protected function longNameOverride(): ?LongNameMode
    {
        return null;
    }

    /**
     * Why the file keeps the name it has although the media manager suggests `$rename`, or null
     * when the task renames it. Rename Files in Media Manager keeps a name Shorten Long Paths for
     * Windows gave the file, and the name of a file a person decided holds another episode than
     * the one Sonarr has it under.
     */
    protected function keepsItsName(TaskRunFile $taskRunFile, MediaManagerFileRename $rename): ?TaskSkip
    {
        return null;
    }

    /**
     * Work done on the title before its names are read, such as moving its files to the episodes a
     * person chose, which returns the reason every file of the title is skipped, or null.
     *
     * @param list<TaskRunFile> $files
     */
    protected function beforePlanning(MediaManagerTitle $title, MediaManagerFileRenamer $renamer, array $files): ?TaskSkip
    {
        return null;
    }

    /** Why a file the media manager suggests no new name for keeps its name. */
    protected function keptNameSkip(TaskRunFile $taskRunFile): TaskSkip
    {
        return TaskSkip::of(self::ALREADY_NAMED, manager: $this->source());
    }

    /** The title the batch that runs resolved, or null. */
    protected function resolvedTitle(): ?MediaManagerTitle
    {
        return $this->title;
    }

    /** The title folder of the batch that runs, '' when it has none. */
    protected function titlePath(): string
    {
        return $this->titlePath;
    }

    /** Whether the file is one this task renames. */
    protected function selects(TaskRunFile $taskRunFile): bool
    {
        return true;
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->releaseHeldSidecars();
        $this->title = null;
        $this->renamer = null;
        $this->titlePath = '';
        $this->titleSkipReport = null;
        $this->plan = [];
        $this->planned = [];
        $this->rings = [];
        $this->traded = [];
        $this->renumbered = [];
        $this->notClaimed = null;
        $this->mayStillRename = false;
        $this->placedBeside = [];
        $this->dryNames = [];
        $this->renamedAny = false;
        $this->adjustedAny = false;

        $files = array_values(array_filter($batch->getTaskRunFiles(), fn(TaskRunFile $file): bool => $this->selects($file)));
        if ($files === []) {
            return;
        }

        $this->titlePath = $this->titlePathResolver->getTitlePath($files[0]->getRealPath());
        if ($this->titlePath === '') {
            return;
        }

        $resolved = $this->titles->resolveTitle($this->titlePath)->log($this->resultHandler, __METHOD__);
        if (!$resolved->isSuccess()) {
            $this->titleSkipReport = TaskSkip::of(self::NO_TITLE)->withDetail(FileReportDetail::output($resolved->getMessage()));
            return;
        }
        $this->title = $resolved->getValue();
        $this->renamer = $this->renamers->forType($this->title->type());
        if ($this->renamer === null) {
            $this->titleSkipReport = TaskSkip::of(self::NO_SUGGESTIONS, manager: $this->source());
            return;
        }

        // The rescan comes before anything that moves files to other episodes, because Sonarr writes its own
        // metadata files anew in a rescan, where the old ones wait for their videos' new names.
        $rescanFirst = $this->rescanFirst();
        if ($rescanFirst) {
            $rescanned = $this->rescan();
            if ($rescanned !== null) {
                $this->titleSkipReport = $rescanned;
                return;
            }
        }

        $before = $this->beforePlanning($this->title, $this->renamer, $files);
        if ($before !== null) {
            $this->titleSkipReport = $before;
            return;
        }

        $planned = $this->renamer
            ->planRenames($this->title, $files, $this->adjustments(), $rescanFirst)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            $this->titleSkipReport = TaskSkip::of(self::NO_SUGGESTED_NAMES)->withDetail(FileReportDetail::output($planned->getMessage()));
            return;
        }
        // Sonarr leaves a part ending out of its names, so each part keeps its own, and a part
        // Sonarr does not manage is named from the part beside it.
        $this->plan = MediaManagerPartEndings::kept(
            $planned->getValue(),
            array_values(array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $files)),
            $this->partGroups($files),
        );
        $this->takeTurns($batch, $files);
        $this->writeMovesAheadOfBatch($batch);
    }

    /**
     * The new path of each file of the batch that the run renames on its own, in Sonarr or Radarr or in the
     * app, as the batch's plan says, for the moves the batch writes down before the first of them. A file
     * of a ring is in the list of its trade, and a file that keeps its name, is skipped, or whose new name
     * another file has is left to its own step, which writes nothing for it.
     */
    #[\Override]
    protected function movesAheadOf(array $paths): array
    {
        $moves = [];
        foreach ($paths as $path) {
            $planned = $this->planned[$path] ?? null;
            if ($planned === null || !$planned->isMade() || $planned->kept !== null || $planned->rename->skipReason !== null
                || $planned->fitted?->isFailure() === true || $planned->rename->newPath === $planned->rename->oldPath
                || isset($this->rings[$path]) || $this->isNameTaken($planned->rename)) {
                continue;
            }
            $moves[$path] = $planned->rename->newPath;
        }

        return $moves;
    }

    /** What Sonarr and Radarr record for each file the app renames itself, as its own step keeps it. */
    #[\Override]
    protected function keepRecordsAhead(array $moves): ?Result
    {
        $byApp = array_filter($moves, fn(string $newPath, string $oldPath): bool => $this->planned[$oldPath]->byApp ?? false, ARRAY_FILTER_USE_BOTH);

        return $byApp === [] ? null : $this->fileRecords->keep($byApp, RenamedFilePlace::Held);
    }

    /**
     * The title folders of the files the app renames itself, for the media servers. A rename Sonarr or
     * Radarr makes is told as each one is asked for, because Tabularr asks the media manager about none.
     */
    #[\Override]
    protected function announceMovesAhead(array $moves): void
    {
        $this->fileTransfer->announceMovesAhead(array_values(array_filter($moves, fn(array $move): bool => $this->planned[$move[0]]->byApp ?? false)));
    }

    /**
     * Works out what the run does with each file, and puts the files in the order in which each new
     * name is free when its turn comes. The files of a ring trade names when the first of them comes.
     *
     * @param list<TaskRunFile> $files
     */
    private function takeTurns(BatchContext $batch, array $files): void
    {
        $moves = [];
        foreach ($files as $file) {
            $path = $file->getRealPath();
            $rename = $this->plan[$path] ?? null;
            if ($rename === null) {
                continue;
            }
            $this->planned[$path] = $this->plannedFor($file, $rename);
            if ($this->planned[$path]->isMade()) {
                $moves[$path] = $this->planned[$path]->rename->newPath;
            }
        }
        $turns = RenameTurns::of($moves);
        foreach ($turns->rings as $ring) {
            $this->rings += array_fill_keys($ring, $ring);
        }
        $order = array_flip($turns->order);
        $batchFiles = array_values($batch->getTaskRunFiles());
        usort($batchFiles, static fn(TaskRunFile $a, TaskRunFile $b): int => ($order[$a->getRealPath()] ?? PHP_INT_MAX) <=> ($order[$b->getRealPath()] ?? PHP_INT_MAX));
        $batch->setTaskRunFiles($batchFiles);
        $this->renumbered = $this->renumberedOf($moves, $turns);
    }

    /**
     * The files that get another episode's number, or a name another file of the run has now, when Sonarr
     * or Radarr renames one of the run's files. Sonarr counts a subtitle or another file it finds as one of
     * the episode its name numbers, and with each rename it makes, it renames those of every episode of the
     * series after that episode's video, so it would give what is beside one of these files to another video.
     *
     * @param array<string, string> $moves The new path of each file the run renames, by its path now.
     * @return list<string>
     */
    private function renumberedOf(array $moves, RenameTurns $turns): array
    {
        if ($this->held !== null || $this->runOptions->isDryRun() || !array_any($this->planned, static fn(PlannedMediaManagerRename $planned): bool => $planned->isMade() && !$planned->byApp)) {
            return [];
        }
        $taken = array_fill_keys($turns->waitsFor, true);

        return array_values(array_filter(
            array_map(strval(...), array_keys($moves)),
            static fn(string $path): bool => isset($turns->waitsFor[$path]) || isset($taken[$path]) || EpisodeNumberRewriter::changesNumber(basename($path), basename($moves[$path])),
        ));
    }

    /**
     * Claims the file with the others of its ring. The first of the files {@see renumberedOf()} gives is
     * claimed with all of them, and what is beside each is then put aside until its video is renamed. While
     * one of them cannot be claimed, as a file another run has in work, all of them keep their names.
     *
     * @param list<string> $ring
     * @return Result<ProcessOutcome|null>
     */
    private function claimWithOthers(TaskRunFile $taskRunFile, array $ring): Result
    {
        $path = $taskRunFile->getRealPath();
        if (!in_array($path, $this->renumbered, true)) {
            return $this->claimFileForMutation($taskRunFile, $this->alongWith($path, $ring));
        }
        if ($this->notClaimed !== null) {
            return $this->notClaimed;
        }
        $claim = $this->claimFileForMutation($taskRunFile, $this->alongWith($path, array_values(array_unique([...$ring, ...$this->renumbered]))));
        if ($claim->isFailureOrNoOp()) {
            // Each file would wait as long again for the one that another run has in work.
            $this->notClaimed = $claim->isFailure() ? $claim : null;

            return $claim;
        }
        $held = $this->holdSidecars($this->renumbered);
        if ($held->isFailure()) {
            $this->notClaimed = Result::fileSystemFailure('Could not rename the file')->withCause($held)->withCategory(LogCategory::forClass(self::class));

            return $this->notClaimed;
        }
        $this->renumbered = [];

        return $claim;
    }

    /** What the run does with a file the media manager suggests a name for: the name it gets, or why it keeps the one it has. */
    private function plannedFor(TaskRunFile $taskRunFile, MediaManagerFileRename $rename): PlannedMediaManagerRename
    {
        $kept = $this->keepsItsName($taskRunFile, $rename);
        if ($kept !== null || $rename->skipReason !== null) {
            return new PlannedMediaManagerRename($rename, basename($rename->newPath), false, $kept);
        }
        $requestedName = basename($rename->newPath);
        // A name with a part ending, and a part Sonarr does not manage, are the app's to write.
        $byApp = $this->adjustments()->any() || $rename->writtenByApp;
        if (!$this->fitsLongNames()) {
            return new PlannedMediaManagerRename($rename, $requestedName, $byApp);
        }
        $fitted = $this->renamedNameFitter->fit($rename->oldPath, $rename->newPath, true, $this->longNameOverride());
        if ($fitted->isSuccess() && $fitted->getValue() !== $rename->newPath) {
            $rename = MediaManagerFileRename::rename($rename->fileId, $rename->oldPath, $fitted->getValue());
            $byApp = true;
        }

        return new PlannedMediaManagerRename($rename, $requestedName, $byApp, null, $fitted);
    }

    /**
     * The groups of the run's files a person chose as the parts of one episode, part 1 first, by
     * path, which get the endings ` - part1`, ` - part2`, and so on. None by default.
     *
     * @param list<TaskRunFile> $files
     * @return list<list<string>>
     */
    protected function partGroups(array $files): array
    {
        return [];
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($this->titleSkipReport !== null && $this->selects($taskRunFile)) {
            return ItemResult::skipped($this->titleSkipReport);
        }

        if (!$this->selects($taskRunFile)) {
            return ItemResult::unchanged(TaskSkip::of(self::NOT_TEMPORARY));
        }
        if ($this->title === null || $this->renamer === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_MEDIA_MANAGER));
        }

        $planned = $this->planned[$taskRunFile->getRealPath()] ?? null;
        if ($planned === null) {
            return ItemResult::unchanged($this->keptNameSkip($taskRunFile));
        }
        if ($planned->kept !== null) {
            return ItemResult::unchanged($planned->kept);
        }
        $rename = $planned->rename;
        if ($rename->skipReason !== null) {
            $this->logger->warning($rename->skipReason);
            $skip = $rename->leavesTitleFolder ? TaskSkip::of(self::LEAVES_TITLE_FOLDER) : TaskSkip::of(self::STALE_NAME);
            return ItemResult::skipped($skip->withDetail(FileReportDetail::text($rename->skipReason)));
        }
        $planned->fitted?->log($this->resultHandler, __METHOD__);
        if ($planned->fitted?->isFailure() === true) {
            return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($planned->fitted->getMessage())), 'Skipped: ' . $planned->fitted->getMessage());
        }
        if ($rename->newPath === $rename->oldPath) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_SHORTENED, manager: $this->source()));
        }
        $ring = $this->rings[$rename->oldPath] ?? [];
        if ($ring !== [] && !$this->runOptions->isDryRun()) {
            if (!isset($this->traded[$rename->oldPath])) {
                $claim = $this->claimWithOthers($taskRunFile, $ring);
                if ($claim->isFailureOrNoOp()) {
                    return $claim;
                }
                $this->tradeNames($ring);
            }

            return $this->traded[$rename->oldPath];
        }
        // Sonarr and Radarr give a file no name another file has, and answer as if they had.
        if ($ring === [] && $this->isNameTaken($rename)) {
            return ItemResult::skipped(TaskSkip::of(self::NAME_TAKEN, name: basename($rename->newPath)));
        }

        if ($this->runOptions->isDryRun()) {
            $this->dryNames[PathNormalizer::onDiskKey($rename->oldPath)] = true;
            $this->dryNames[PathNormalizer::onDiskKey($rename->newPath)] = false;
            // Sonarr or Radarr renames the extra files it knows of itself, and the app renames
            // the rest after it, so every sidecar under the old name ends under the new one.
            $sidecars = $this->sidecarFiles->wouldRenameWith($rename->oldPath, $rename->newPath, $this->longNameOverride())->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($this->report($planned, true, $sidecars->isSuccess() ? $sidecars->getValue() : []))->build(),
                'Dry run: the file would be renamed.',
                LogLevel::Verbose,
            );
        }

        $claim = $this->claimWithOthers($taskRunFile, []);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $renamed = $this->renameOne($planned, inRing: false);
        if ($renamed->isRuntimeFailure()) {
            return ItemResult::skipped(TaskSkip::of(self::RENAME_UNFINISHED)->withDetail(FileReportDetail::output((string) $renamed->getCause()?->getMessage())));
        }
        if ($renamed->isFailure()) {
            return $renamed;
        }
        $this->renamedAny = true;
        $this->followMadeElsewhere($renamed->getValue()['elsewhere'], $rename->oldPath, $rename->newPath);

        return Result::successWithObject($this->changed($planned, $rename->newPath, $renamed->getValue()['moved']));
    }

    /**
     * Puts the files beside the videos at `$videoPaths` aside until each video has its name in the end,
     * see {@see NameTrades::hold()}.
     *
     * @param list<string> $videoPaths
     * @return Result<HeldSidecars|null>
     */
    protected function holdSidecars(array $videoPaths): Result
    {
        $held = $this->nameTrades->hold($videoPaths);
        $this->held = $held->isSuccess() ? $held->getValue() : null;

        return $held;
    }

    /** @param list<SidecarMove> $moves */
    private function notePlaced(array $moves): void
    {
        foreach ($moves as $move) {
            $file = $move->isFolder ? null : self::fileAt($move->newPath);
            if ($file !== null) {
                $this->placedBeside[$move->newPath] = $file;
            }
        }
    }

    /** @return array{int, int, int}|null */
    private static function fileAt(string $path): ?array
    {
        $stat = @stat(WindowsLongPath::forPhp($path));

        return $stat === false ? null : [(int) $stat['ino'], (int) $stat['size'], (int) $stat['mtime']];
    }

    /**
     * Gives each file that waited beside a video the name Tabularr gave it when a later rename of Sonarr in
     * the batch changed it. Sonarr renames every subtitle it knows of in the series with each file it
     * renames, and keeps a part of the old name that it read as the subtitle's title. Sonarr then scans the
     * title for the names that are in place.
     */
    private function giveNamesBack(): void
    {
        $folders = [];
        foreach (array_keys($this->placedBeside) as $path) {
            $folders[dirname($path)][] = basename($path);
        }
        foreach ($folders as $folder => $placed) {
            $listed = $this->sidecarFiles->folderNames((string) $folder)->log($this->resultHandler, __METHOD__);
            $names = $listed->isSuccess() ? $listed->getValue() : $placed;
            $others = null;
            foreach (array_diff($placed, $names) as $name) {
                $path = PathNormalizer::join((string) $folder, $name);
                $others ??= array_map(static fn(string $other): ?array => self::fileAt(PathNormalizer::join((string) $folder, $other)), array_combine($rest = array_values(array_diff($names, $placed)), $rest));
                $same = array_keys($others, $this->placedBeside[$path], true);
                if (count($same) === 1 && $this->fileTransfer->rename(PathNormalizer::join((string) $folder, $same[0]), $path)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                    $this->adjustedAny = true;
                }
            }
        }
    }

    /** Gives the files that still wait beside the batch's videos their names back, or leaves them to the next run. */
    protected function releaseHeldSidecars(bool $toTheNextRun = false): void
    {
        $held = $this->held;
        $this->held = null;
        if ($held !== null) {
            $this->nameTrades->releaseRest($held, $toTheNextRun);
        }
    }

    /** Whether another file has the new name, or would have it once a dry run's renames were made. */
    private function isNameTaken(MediaManagerFileRename $rename): bool
    {
        $dry = $this->dryNames[PathNormalizer::onDiskKey($rename->newPath)] ?? null;
        if ($dry !== null) {
            return !$dry;
        }

        return $this->fileTransfer->isThere($rename->newPath) && !$this->fileTransfer->sameFileUnderAnotherCase($rename->oldPath, $rename->newPath);
    }

    /**
     * Renames one file, in Sonarr or Radarr or in the app, and the sidecars they left behind, and gives
     * the sidecars the app moved and the ones they moved. The sidecars are written down before the video
     * moves, so a run stopped in between leaves them for the next run to move rather than at a name no
     * video has. The ones Sonarr or Radarr renames itself are gone from the old name by then, so the
     * next run leaves them be.
     *
     * A runtime failure means that Sonarr or Radarr may still rename the file. The sidecars then go to
     * the next run, which moves them only when the video has its new name by then. In a ring they go
     * nowhere, because the trade gives every file its name back or goes on at once, and a name that is
     * taken again is one Sonarr and Radarr give no file.
     *
     * @return Result<array{moved: list<SidecarMove>, elsewhere: list<SidecarMove>}>
     */
    private function renameOne(PlannedMediaManagerRename $planned, bool $inRing): Result
    {
        $rename = $planned->rename;
        $override = $this->longNameOverride();
        if ($this->renamer === null || $this->title === null) {
            return Result::invalidArgumentFailure('No media manager owns this title.');
        }
        $owed = $this->sidecarFiles->writeDown($rename->oldPath, $rename->newPath, $override, byMediaManager: !$planned->byApp)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        // The files of a ring are in the list of the trade until they all have their names. The sidecars go into
        // the list with the video, those Sonarr or Radarr renames too, by the names the row expects them to get,
        // and one that did not move there leaves the list again once the file's step ends.
        $noted = $inRing ? null : $this->writeMovesForUndo([$rename->oldPath => $rename->newPath], $this->sidecarFiles->movesWrittenDown($owed->getValue()))->log($this->resultHandler, __METHOD__);
        if ($noted?->isFailure() === true) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($noted);
        }
        // Sonarr and Radarr know a file again that they renamed themselves, and no other, so what they record
        // for the others is written down, for the files of a ring by tradeNames().
        $kept = $planned->byApp && !$inRing ? $this->fileRecords->keep([$rename->oldPath => $rename->newPath], RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__) : null;
        if ($kept?->isFailure() === true) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($kept);
        }
        $held = $this->held?->holds($rename->oldPath) === true ? $this->held : null;
        $aimed = $held === null ? null : $this->nameTrades->aim($held, $rename->oldPath, $rename->newPath);
        if ($aimed?->isFailure() === true) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($aimed);
        }
        // What Sonarr or Radarr renames beside the video may get a file name of its own format, which the
        // folder's listing after the rename finds by the file itself.
        $before = $planned->byApp ? ['files' => [], 'names' => []] : $this->sidecarFiles->filesBefore($owed->getValue());
        try {
            $renamed = $planned->byApp
                ? $this->renameInApp($rename)
                : $this->renameInMediaManager($this->renamer, $this->title, $rename);
            if ($renamed->isFailure()) {
                if ($renamed->isRuntimeFailure()) {
                    $renamed->log($this->resultHandler, __METHOD__);
                }
                // A media manager that says it renamed the video, which this host does not see yet, hands
                // the sidecars to the next run too, which moves them once it does.
                if (!$inRing && ($renamed->isRuntimeFailure() || $renamed->isFileNotFoundFailure())) {
                    $this->mayStillRename = $this->mayStillRename || $held !== null;
                    $this->sidecarFiles->handOver($owed->getValue());
                } else {
                    $this->sidecarFiles->settle($owed->getValue());
                }

                return $renamed;
            }
            $elsewhere = $this->sidecarFiles->madeElsewhere($owed->getValue(), $before);
            $sidecars = $this->sidecarFiles->renameWith($rename->oldPath, $rename->newPath, $override)->log($this->resultHandler, __METHOD__);
            $this->sidecarFiles->followed($owed->getValue());
            $released = $held === null ? [] : $this->nameTrades->release($held, $rename->oldPath, $rename->newPath);
            $this->notePlaced($released);

            return Result::successWithArray(['moved' => [...$released, ...$sidecars->isSuccess() ? $sidecars->getValue() : []], 'elsewhere' => $elsewhere], 'The file has its new name.', LogLevel::Debug);
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue(), mayStillMove: !$planned->byApp);
        }
    }

    /**
     * The files a claim of `$current` holds too: the others of `$paths`, which are renamed with it, and
     * every sidecar of each.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function alongWith(string $current, array $paths): array
    {
        $along = [];
        foreach ($paths as $path) {
            $sidecars = $this->sidecarFiles->wouldRenameWith($path, $this->planned[$path]->rename->newPath, $this->longNameOverride());
            $along = [...$along, ...($path === $current ? [] : [$path]), ...MovedAlong::ofSidecars($sidecars->isSuccess() ? $sidecars->getValue() : [])];
        }

        return array_values(array_unique($along));
    }

    /**
     * Has the files of a ring trade names under the claim of the first of them, and writes down what
     * became of each. The batch settles them together while the trade is still written down, so a run
     * stopped at any moment leaves either a trade that Tabularr finishes or files the library lists.
     *
     * @param non-empty-list<string> $ring
     */
    private function tradeNames(array $ring): void
    {
        $members = array_map(function (string $path): NameTradeMember {
            $rename = $this->planned[$path]->rename;
            $beside = $this->sidecarFiles->wouldRenameWith($path, $rename->newPath, $this->longNameOverride());

            return new NameTradeMember($path, $rename->newPath, $this->planned[$path]->byApp, expected: $beside->isSuccess() ? $beside->getValue() : []);
        }, $ring);
        $moved = [];
        $elsewhere = [];
        $kept = $this->fileRecords->keep(array_column($members, 'newPath', 'oldPath'), RenamedFilePlace::Held)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            foreach ($ring as $path) {
                $this->traded[$path] = Result::databaseFailure('Could not rename the file')->withCause($kept);
            }

            return;
        }
        $traded = $this->nameTrades->carryOut($members, function (int $place) use ($ring, &$moved, &$elsewhere): Result {
            $renamed = $this->renameOne($this->planned[$ring[$place]], inRing: true);
            if ($renamed->isSuccess()) {
                $moved[$place] = $renamed->getValue()['moved'];
                $elsewhere[$place] = $renamed->getValue()['elsewhere'];
            }

            return $renamed;
        }, $this->held, function (NameTradeEnd $end) use ($ring, &$moved, &$elsewhere): void {
            $this->landTrade($ring, $end, $moved, $elsewhere);
        })->log($this->resultHandler, __METHOD__);
        if ($traded->isFailure()) {
            foreach ($ring as $path) {
                $this->traded[$path] = Result::databaseFailure('Could not rename the file')->withCause($traded);
            }

            return;
        }
        $end = $traded->getValue();
        $end->failure?->log($this->resultHandler, __METHOD__);
        if ($end->finished) {
            return;
        }
        // Sonarr or Radarr scans the title for the names that are in place, and once more when the trade
        // is finished.
        $this->noteTraded($ring, $end);
        $skip = TaskSkip::of(self::RENAME_UNFINISHED);
        $this->traded = array_fill_keys($ring, ItemResult::skipped($end->why === null ? $skip : $skip->withDetail(FileReportDetail::text($end->why)))) + $this->traded;
    }

    /**
     * Notes that the batch renamed files, and whether the app gave one of them its name, which Sonarr or
     * Radarr has not seen, so they scan the title for it.
     *
     * @param non-empty-list<string> $ring
     */
    private function noteTraded(array $ring, NameTradeEnd $end): void
    {
        $this->renamedAny = $this->renamedAny || array_any($ring, static fn(string $path, int $place): bool => ($end->at[$place] ?? $path) !== $path);
        $this->adjustedAny = $this->adjustedAny || $end->movedByApp !== [];
    }

    /**
     * Writes down what became of each file of a trade that ended, and settles them together.
     *
     * @param non-empty-list<string> $ring
     * @param array<int, list<SidecarMove>> $moved
     * @param array<int, list<SidecarMove>> $elsewhere
     */
    private function landTrade(array $ring, NameTradeEnd $end, array $moved, array $elsewhere): void
    {
        $this->noteTraded($ring, $end);
        $at = [];
        foreach ($ring as $place => $path) {
            $at[$path] = $end->at[$place] ?? $path;
        }
        $this->fileRecords->landed($at);
        $outcomes = [];
        foreach ($ring as $place => $path) {
            $planned = $this->planned[$path];
            $at = $end->at[$place] ?? $path;
            if ($at === $path) {
                $cause = $end->failure?->getCause()?->getMessage() ?? $end->failure?->getMessage() ?? '';
                $skip = TaskSkip::of(self::RENAME_UNFINISHED);
                $this->traded[$path] = ItemResult::skipped($cause === '' ? $skip : $skip->withDetail(FileReportDetail::output($cause)));
                continue;
            }
            // One library row follows each old name, the file that waited first, when Sonarr wrote a file of
            // its own at that name meanwhile.
            $sidecars = [];
            foreach ([...$end->sidecars[$place] ?? [], ...$moved[$place] ?? []] as $move) {
                if ($move->oldPath !== $move->newPath) {
                    $sidecars[$move->oldPath] ??= $move;
                }
            }
            $this->notePlaced(array_values($sidecars));
            $outcomes[$path] = $this->changed($planned, $at, array_values($sidecars), $elsewhere[$place] ?? []);
            $this->traded[$path] = Result::successWithObject($outcomes[$path]);
        }
        $this->settleTogether($outcomes);
    }

    /**
     * The outcome of a file that has its new name, with the sidecars the app moved, which its report
     * names, and the ones Sonarr or Radarr moved, whose library rows follow with the file's.
     *
     * @param list<SidecarMove> $sidecars
     * @param list<SidecarMove> $elsewhere
     */
    private function changed(PlannedMediaManagerRename $planned, string $newPath, array $sidecars, array $elsewhere = []): ProcessOutcome
    {
        return (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->withOutputs([
                new OutputFile($newPath, OutputKind::Move),
                ...OutputFile::movedSidecars([...$sidecars, ...$elsewhere]),
            ])
            ->report($this->report($planned, false, $sidecars))
            ->build();
    }

    /**
     * Has the library row of each sidecar that Sonarr or Radarr renamed with the video follow it,
     * as the recovery of a stopped run has them follow, because Sonarr renames every file named
     * after the video that it knows of, and the next library scan would otherwise count each one
     * as missing. The sidecars the task renames itself are outputs of the rename instead, and a run
     * that offers Undo writes down here each one that its list did not take with the video's move, as one
     * Sonarr gave a name of its own format.
     *
     * @param list<SidecarMove> $elsewhere
     */
    private function followMadeElsewhere(array $elsewhere, string $oldVideoPath, string $videoPath): void
    {
        foreach ($elsewhere as $made) {
            foreach ($made->isFolder ? SidecarFiles::filesOf($made) : [$made->oldPath => $made->newPath] as $oldPath => $newPath) {
                $this->libraryRows->follow($oldPath, $newPath);
            }
            if ($this instanceof RecordsMovesForUndoInterface && !$this->isSidecarWrittenDown($oldVideoPath, $made)) {
                RenameMoveList::recordSidecar($this->getResultRecorder(), $made->oldPath, $made->newPath, $videoPath);
            }
        }
    }

    /** Whether the batch that ran last renamed a file, in Sonarr or Radarr or in the app. */
    protected function renamedAny(): bool
    {
        return $this->renamedAny;
    }

    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        $this->releaseHeldSidecars($this->mayStillRename);
        $this->giveNamesBack();
        if (!$this->renamedAny) {
            return;
        }

        // A name the app wrote is one Sonarr or Radarr has not seen, so it rescans to pick
        // the file up under that name. A RenameFiles rename is already in its records. The
        // media servers hear of the title from the run's title completion, because each
        // rename is marked as needing an update.
        if ($this->adjustedAny) {
            $this->rescan();
        }
    }

    /** Rescans the title and waits, returning the reason the title is skipped, or null when it completed. */
    private function rescan(): ?TaskSkip
    {
        if ($this->title === null) {
            return null;
        }

        $rescanned = $this->titles
            ->rescanAndWait($this->title, mayAddTitles: false)
            ->log($this->resultHandler, __METHOD__);

        return $rescanned->isFailure() ? TaskSkip::of(self::RESCAN_UNFINISHED)->withDetail(FileReportDetail::output($rescanned->getMessage())) : null;
    }

    /**
     * A runtime failure means Sonarr or Radarr gave no answer and may still rename the file,
     * so the caller skips it. A file-not-found failure means it reported the rename complete
     * and this host does not see the new name yet. Any other failure means the rename did not
     * happen.
     *
     * @return Result<null>
     */
    private function renameInMediaManager(MediaManagerFileRenamer $renamer, MediaManagerTitle $title, MediaManagerFileRename $rename): Result
    {
        $this->fileTransfer->announceMove($rename->oldPath, $rename->newPath);
        $command = $renamer
            ->renameAndWait($title, [$rename->fileId])
            ->log($this->resultHandler, __METHOD__);
        if ($command->isRuntimeFailure()) {
            return Result::runtimeFailure('The rename did not finish', LogLevel::Warning)->withCause($command);
        }
        if ($command->isFailure()) {
            return Result::commandFailure('The rename did not finish')->withCause($command);
        }

        // Sonarr or Radarr may rename on another host, and this host's network client can
        // keep answering for the old name for seconds after the command completes.
        if (!$this->remoteRenameWait->untilSeen($rename->oldPath, $rename->newPath)) {
            return Result::fileNotFoundFailure(
                "The media manager reported the rename complete, but the file is missing\n"
                . LogText::name($title->connectionName()) . "\n" . LogText::path($rename->newPath),
            );
        }

        return Result::success();
    }

    /** @return Result<null> */
    private function renameInApp(MediaManagerFileRename $rename): Result
    {
        $moved = $this->fileTransfer
            ->move($rename->oldPath, $rename->newPath, $this->transferOptions('Renaming', $rename->oldPath, true))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($moved);
        }

        $this->adjustedAny = true;

        return Result::success();
    }

    /** The connection that supplies the suggested names. */
    private function source(): string
    {
        if ($this->title === null) {
            return 'The media manager';
        }
        return $this->title->displayName();
    }

    /**
     * "Renamed to the name Sonarr suggests", with "adjusted" when an adjustment is on, and the sidecars
     * that followed.
     *
     * @param list<SidecarMove> $sidecars
     */
    private function report(PlannedMediaManagerRename $planned, bool $dryRun, array $sidecars): FileReport
    {
        $newName = basename($planned->rename->newPath);
        $summary = sprintf(
            '%s to the %sname %s suggests',
            $dryRun ? 'Would rename' : 'Renamed',
            $this->adjustments()->any() ? 'adjusted ' : '',
            $this->source(),
        );

        return RenameReport::withSidecars(
            ShortenedNameReport::withShortened(RenameReport::withNewName(FileReport::summary($summary), $dryRun, $newName), $planned->requestedName, $newName, $this->longNameOverride()),
            $sidecars,
        );
    }
}
