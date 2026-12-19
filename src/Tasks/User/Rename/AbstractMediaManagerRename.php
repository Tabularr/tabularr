<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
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

    #[SkipReason(when: 'Sonarr or Radarr gives no answer to the rename before the wait ends. It may still rename the file.', blocked: true)]
    private const string RENAME_UNFINISHED = 'The rename did not finish';

    private ?MediaManagerTitle $title = null;
    private ?MediaManagerFileRenamer $renamer = null;
    private string $titlePath = '';
    private ?TaskSkip $titleSkipReport = null;

    /** @var array<string, MediaManagerFileRename> */
    private array $plan = [];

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
        $this->title = null;
        $this->renamer = null;
        $this->titlePath = '';
        $this->titleSkipReport = null;
        $this->plan = [];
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

        $before = $this->beforePlanning($this->title, $this->renamer, $files);
        if ($before !== null) {
            $this->titleSkipReport = $before;
            return;
        }

        $rescanFirst = $this->rescanFirst();
        if ($rescanFirst) {
            $rescanned = $this->rescan();
            if ($rescanned !== null) {
                $this->titleSkipReport = $rescanned;
                return;
            }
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

        $rename = $this->plan[$taskRunFile->getRealPath()] ?? null;
        if ($rename === null) {
            return ItemResult::unchanged($this->keptNameSkip($taskRunFile));
        }
        $kept = $this->keepsItsName($taskRunFile, $rename);
        if ($kept !== null) {
            return ItemResult::unchanged($kept);
        }
        if ($rename->skipReason !== null) {
            $this->logger->warning($rename->skipReason);
            $skip = $rename->leavesTitleFolder ? TaskSkip::of(self::LEAVES_TITLE_FOLDER) : TaskSkip::of(self::STALE_NAME);
            return ItemResult::skipped($skip->withDetail(FileReportDetail::text($rename->skipReason)));
        }

        $requestedName = basename($rename->newPath);
        // A name with a part ending, and a part Sonarr does not manage, are the app's to write.
        $renameInApp = $this->adjustments()->any() || $rename->writtenByApp;
        $override = $this->longNameOverride();
        if ($this->fitsLongNames()) {
            $fitted = $this->renamedNameFitter->fit($rename->oldPath, $rename->newPath, true, $override)->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return ItemResult::skipped(TaskSkip::of(self::TOO_LONG)->withDetail(FileReportDetail::text($fitted->getMessage())), 'Skipped: ' . $fitted->getMessage());
            }
            if ($fitted->getValue() !== $rename->newPath) {
                $rename = MediaManagerFileRename::rename($rename->fileId, $rename->oldPath, $fitted->getValue());
                $renameInApp = true;
            }
        }
        $newName = basename($rename->newPath);
        if ($rename->newPath === $rename->oldPath) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_SHORTENED, manager: $this->source()));
        }

        if ($this->runOptions->isDryRun()) {
            // Sonarr or Radarr renames the extra files it knows of itself, and the app renames
            // the rest after it, so every sidecar under the old name ends under the new one.
            $sidecars = $this->sidecarFiles->wouldRenameWith($taskRunFile->getRealPath(), $rename->newPath, $override)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(RenameReport::withSidecars(
                        ShortenedNameReport::withShortened($this->report($newName, true), $requestedName, $newName, $override),
                        $sidecars->isSuccess() ? $sidecars->getValue() : [],
                    ))
                    ->build(),
                'Dry run: the file would be renamed.',
                LogLevel::Verbose,
            );
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // Written down before the video moves, so a run stopped in between leaves the sidecars
        // for the next run to move rather than at a name no video has. The ones Sonarr or Radarr
        // renames itself are gone from the old name by then, so the next run leaves them be.
        $owed = $this->sidecarFiles->writeDown($taskRunFile->getRealPath(), $rename->newPath, $override)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        try {
            $renamed = $renameInApp
                ? $this->renameInApp($rename)
                : $this->renameInMediaManager($this->renamer, $this->title, $rename);
            if ($renamed->isRuntimeFailure()) {
                $renamed->log($this->resultHandler, __METHOD__);
                // A rename the media manager did not finish may still finish, so the moves go to the
                // next run, which moves the sidecars only when the video has its new name by then.
                $this->sidecarFiles->handOver($owed->getValue());

                return ItemResult::skipped(TaskSkip::of(self::RENAME_UNFINISHED)->withDetail(FileReportDetail::output((string) $renamed->getCause()?->getMessage())));
            }
            if ($renamed->isFailure()) {
                // A media manager that says it renamed the video, which this host does not see yet, hands
                // the sidecars to the next run, which moves them once it does.
                if ($renamed->isFileNotFoundFailure()) {
                    $this->sidecarFiles->handOver($owed->getValue());
                } else {
                    $this->sidecarFiles->settle($owed->getValue());
                }

                return $renamed;
            }

            $this->renamedAny = true;
            $this->followMadeElsewhere($owed->getValue());
            $sidecars = $this->sidecarFiles->renameWith($taskRunFile->getRealPath(), $rename->newPath, $override)->log($this->resultHandler, __METHOD__);
            $this->sidecarFiles->followed($owed->getValue());
            $moved = $sidecars->isSuccess() ? $sidecars->getValue() : [];

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->markNeedsUpdate()
                    ->withOutputs([
                        new OutputFile($rename->newPath, OutputKind::Move),
                        ...OutputFile::movedSidecars($moved),
                    ])
                    ->report(RenameReport::withSidecars(
                        ShortenedNameReport::withShortened($this->report($newName, false), $requestedName, $newName, $override),
                        $moved,
                    ))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue(), mayStillMove: !$renameInApp);
        }
    }

    /**
     * Has the library row of each sidecar that Sonarr or Radarr renamed with the video follow it,
     * as the recovery of a stopped run has them follow, because Sonarr renames every file named
     * after the video that it knows of, and the next library scan would otherwise count each one
     * as missing. The sidecars the task renames itself are outputs of the rename instead.
     */
    private function followMadeElsewhere(int $owed): void
    {
        foreach ($this->sidecarFiles->madeElsewhere($owed) as $made) {
            foreach ($made->isFolder ? SidecarFiles::filesOf($made) : [$made->oldPath => $made->newPath] as $oldPath => $newPath) {
                $this->libraryRows->follow($oldPath, $newPath);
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
            ->rescanAndWait($this->title)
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

    /** "Renamed to the name Sonarr suggests", with "adjusted" when an adjustment is on. */
    private function report(string $newName, bool $dryRun): FileReport
    {
        $source = $this->source();
        $summary = sprintf(
            '%s to the %sname %s suggests',
            $dryRun ? 'Would rename' : 'Renamed',
            $this->adjustments()->any() ? 'adjusted ' : '',
            $source,
        );

        return RenameReport::withNewName(FileReport::summary($summary), $dryRun, $newName);
    }
}
