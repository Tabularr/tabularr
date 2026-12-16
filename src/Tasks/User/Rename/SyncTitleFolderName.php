<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaManager\TitleFolders\WrongTitleHeldNotice;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Locking\FolderClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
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
    description: 'Series and movie folders are renamed to match Sonarr or Radarr\'s suggested names.',
    changeVerb: 'renamed',
    resultWords: ['noun' => 'title folder', 'nouns' => 'title folders'],
    icon: 'fa-folder',
    category: 'rename',
    defaults: ['skip_processed' => false, self::OPTION_RENAME_KEPT => false],
    optionsSchema: [
        [
            'key'         => self::OPTION_RENAME_KEPT,
            'type'        => 'checkbox',
            'label'       => 'Rename Kept Folder Names',
            'description' => 'Folders whose names you kept on purpose in Find Renamed Title Folders, and folders that Shorten Long Paths for Windows shortened, are renamed too. When the option is off, a folder that still has its kept name is skipped, and Sonarr or Radarr is not asked about it.',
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
class SyncTitleFolderName extends AbstractBatchProcessor
{
    public const string OPTION_RENAME_KEPT = 'rename_kept';

    #[SkipReason(when: 'The folder still has the name you kept on purpose in Find Renamed Title Folders, and *Rename Kept Folder Names* is off.')]
    private const string KEPT = 'The folder name is kept on purpose';

    #[SkipReason(when: 'The folder still has the shorter name *Shorten Long Paths for Windows* gave it so that its files fit a Windows path, and *Rename Kept Folder Names* is off.')]
    private const string SHORTENED = 'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose';

    #[SkipReason(when: 'The file sits directly in a library root, or outside every library, so it has no title folder to rename.', blocked: true)]
    private const string NO_TITLE_FOLDER = 'The file is not inside a title folder';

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

    /**
     * The title folder each media manager had not finished renaming when the run stopped waiting for
     * it, by the media manager's name, so the run does not wait as long again for every other title.
     *
     * @var array<string, string>
     */
    private array $unfinished = [];

    public function __construct(
        Config                                      $config,
        LoggerInterface                             $logger,
        ResultHandler                               $resultHandler,
        private readonly TitlePathResolver                           $titlePathResolver,
        private readonly MediaManagerPathRouter     $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        BatchLogPresenter                           $presenter,
        private readonly LibraryChangeBroadcaster   $libraryChangeBroadcaster,
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly RemoteRenameWait $remoteRenameWait,
        private readonly MediaTitleFolderChoiceRepository $keeps,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TitleFolderFileUse $fileUse,
        private readonly MovedTitleFolder $movedTitleFolder,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
    }

    /** @return Result<null> */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        // The task object outlives a run, and Sonarr may have finished since the last one.
        $this->unfinished = [];

        return parent::prepareDiscovery();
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
        $itemsForTitle = [];

        foreach ($batch->getTaskRunFiles() as $taskRunFile) {
            if ($titlePath === '') {
                $titlePath = $this->titlePathResolver->getTitlePath($taskRunFile->getRealPath());
            }

            // The array is built here to stay in step with RenameFilesInMediaManager' filtering.
            $itemsForTitle[] = $taskRunFile;
        }

        if ($itemsForTitle === []) {
            return;
        }
        if ($titlePath === '') {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_TITLE_FOLDER)));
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
            $this->setOutcomes($batch, ProcessOutcome::unchanged($keep->isShortened() ? TaskSkip::of(self::SHORTENED) : TaskSkip::of(self::KEPT)), $titlePath);
            return;
        }

        $unfinished = $this->unfinished[$source] ?? null;
        if ($unfinished !== null && !$this->runOptions->isDryRun()) {
            $this->setOutcomes($batch, ProcessOutcome::deferred(FileUseCause::Other, reason: sprintf('%s had not finished the rename of "%s", an earlier title folder of this run, so this one was not asked for. Retry it once %s has finished.', $source, $unfinished, $source))
                ->withReport(FileReport::summary('Deferred: ' . $source . ' has not finished an earlier rename')), $titlePath);
            return;
        }

        // The media manager moves every file of the folder, the files outside the run's selection
        // included, so the run holds each of them until the move is done, and waits for one another
        // run is changing. A title whose folder keeps its name waits for nothing.
        $filesBelow = static fn(): array => MovedAlong::filesBelow($titlePath);
        $claimed = $this->claimFolder($titlePath, $filesBelow, false);
        if ($claimed->isSuccess() && !$claimed->getValue()->isHeld()) {
            $suggested = $renamer->suggestTitleFolder($titlePath)->log($this->resultHandler, __METHOD__);
            $suggestion = $suggested->isSuccess() ? $suggested->getValue() : null;
            if ($suggestion !== null && !$suggestion->holdsAnotherTitle() && $suggestion->suggestedFolder === $suggestion->currentFolder) {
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
            $this->askForRename($batch, $renamer, $titlePath, $itemsForTitle, $source, $claim);
        } finally {
            $this->releaseFolder($claim);
        }
    }

    /**
     * Asks the media manager to rename the folder the run holds, and waits until it has moved it.
     *
     * @param list<TaskRunFile> $itemsForTitle
     */
    private function askForRename(BatchContext $batch, MediaManagerFolderRenamer $renamer, string $titlePath, array $itemsForTitle, string $source, FolderClaim $claim): void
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

        $renamed = $renamer->renameTitleFolder($titlePath, $itemsForTitle)->log($this->resultHandler, __METHOD__);

        if ($renamed->isFailure()) {
            $this->presenter->setShowItemPath(true);
            $failure = Result::commandFailure("The media manager did not rename the title folder\n" . $source)->withCause($renamed);
            $failure->log($this->resultHandler, __METHOD__);
            $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(FileReport::failure($failure)), $titlePath);
            return;
        }

        if ($renamed->isNoOp()) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(
                TaskSkip::of(self::HELD_ELSEWHERE, manager: $source)->withDetail(FileReportDetail::output($renamed->getMessage())),
            ), $titlePath);
            return;
        }

        $rename = $renamed->getValue();
        if ($rename->state === MediaManagerFolderRenameState::HoldsAnotherTitle && $rename->suggestion !== null) {
            $this->setOutcomes($batch, ProcessOutcome::skipped()->withReport(
                TaskSkip::of(self::HOLDS_ANOTHER_TITLE, manager: $source)
                    ->withDetail(FileReportDetail::text(WrongTitleHeldNotice::summary($rename->suggestion, $source)))
                    ->withDetail(FileReportDetail::text(WrongTitleHeldNotice::fix($rename->suggestion, $source))),
            ), $titlePath);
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
        $asks = $this->runOptions->isAskConnectionsToRescan() && $this->libraryChangeBroadcaster->mediaServerTakesChanges($titlePath);
        // A run that holds the files waits for the move whether or not it asks a media server,
        // because another run that took a file while the folder moves would lose it.
        if ($asks || $claim->held !== []) {
            $moved = $this->awaitMove($renamer, $rename, $titlePath);
            if ($moved->isFailure()) {
                if ($moved->isRuntimeFailure()) {
                    $this->unfinished[$source] = basename($titlePath);
                }
                $this->setOutcomes($batch, ProcessOutcome::failed()->withReport(
                    FileReport::summary($source . ' did not finish the rename of the title folder')->withDetail(FileReportDetail::text($moved->getMessage())),
                ), $titlePath);
                return;
            }
            if ($moved->getStatus() === ResultStatus::NoOp) {
                $report = $report->withDetail(FileReportDetail::text(($asks ? 'The media servers were not asked to scan the new folder. ' : '') . $moved->getMessage()));
            } else {
                $this->movedTitleFolder->follow($titlePath, $rename->newTitlePath);
                if ($asks) {
                    $this->libraryChangeBroadcaster->afterMediaManagerMovedFolder($titlePath, $rename->newTitlePath);
                }
            }
        }
        $this->setOutcomes($batch, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTitlePathUpdated($rename->targetFolder))
            ->report($report)
            ->build(), $titlePath, $rename->targetFolder);
    }

    /**
     * Waits until the media manager has moved the folder and this host sees it at its new path. It is
     * a success once it does, and a failure when the media manager had not finished in time, could
     * not be asked, or finished with the folder where it was, because Sonarr and Radarr put the old
     * path back after a move they could not make. It is a no-op when the media manager finished and
     * this host sees the folder at neither path, as on a share that answers late.
     *
     * A media server is asked about the folder only after this, because a request sent while the old
     * folder is going makes Plex remove the title and add it again, without its added date and
     * collections.
     *
     * @return Result<null>
     */
    private function awaitMove(MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, string $titlePath): Result
    {
        $newTitlePath = $rename->newTitlePath;
        $sameFolder = FileTransfer::isCaseOnlyRename($titlePath, $newTitlePath);
        $moved = $renamer->awaitTitleFolderMove($rename)->log($this->resultHandler, __METHOD__);
        if (!$moved->isSuccess()) {
            // A media manager that could not be asked may have moved the folder all the same, so the
            // disk decides, except for a change of letter case alone, which some disks do not show.
            return !$sameFolder && $this->remoteRenameWait->seenNow($titlePath, $newTitlePath)
                ? Result::success()
                : ($moved->isRuntimeFailure() ? Result::runtimeFailure($moved->getMessage()) : Result::commandFailure($moved->getMessage()));
        }
        if ($sameFolder ? is_dir(WindowsLongPath::forPhp($newTitlePath)) : $this->remoteRenameWait->untilSeen($titlePath, $newTitlePath)) {
            return Result::success();
        }

        return is_dir(WindowsLongPath::forPhp($titlePath))
            ? Result::commandFailure('The media manager finished, and the folder is still at its old path.')
            : Result::noOp('The media manager finished, and the folder is not at its new path.');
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
     * The mark of a folder that still has a name kept on purpose, which the run leaves alone unless
     * it renames kept names, or null when the run renames the folder.
     */
    private function keptName(string $titlePath): ?MediaTitleFolderChoice
    {
        if (Cast::toBool($this->taskRunOptions->get(self::OPTION_RENAME_KEPT, false), false)) {
            return null;
        }
        $found = $this->keeps->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
        $keep = $found->isSuccess() ? $found->getValue() : null;

        return $keep !== null && $keep->folderName === basename($titlePath) ? $keep : null;
    }
}
