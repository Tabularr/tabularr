<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTransfer;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaManager\TitleFolders\WrongTitleHeldNotice;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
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
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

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
    defaults: ['skip_processed' => false, ...TitleFolderNameOptions::DEFAULTS, self::OPTION_RENAME_KEPT => false],
    optionsSchema: [
        ...TitleFolderNameOptions::FIELDS,
        [
            'key'         => self::OPTION_RENAME_KEPT,
            'type'        => 'checkbox',
            'label'       => 'Rename Kept Folder Names',
            'description' => 'Folders whose folder names you kept on purpose in Find Renamed Title Folders are renamed too, and so are folders whose folder names Shorten Long Paths for Windows, Replace Special Characters, or Shorten Long Titles gave them. When the option is off, a folder that still has its kept folder name is skipped, and Sonarr or Radarr is not asked about it.',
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
class SyncTitleFolderName extends AbstractBatchProcessor implements RunStartProcessorInterface
{
    public const string OPTION_RENAME_KEPT = 'rename_kept';

    #[SkipReason(when: 'The folder still has the name you kept on purpose in Find Renamed Title Folders, and *Rename Kept Folder Names* is off.')]
    private const string KEPT = 'The folder name is kept on purpose';

    #[SkipReason(when: 'The folder still has the shorter name *Shorten Long Paths for Windows* gave it so that its files fit a Windows path, and *Rename Kept Folder Names* is off.')]
    private const string SHORTENED = 'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder still has the folder name that *Replace Special Characters* or *Shorten Long Titles* gave it in an earlier run, and this run has that option and *Rename Kept Folder Names* off.')]
    private const string GIVEN_BY_OPTION = '{option} gave the folder name, which is kept on purpose';

    #[SkipReason(when: 'The folder already has the folder name that *Replace Special Characters* and *Shorten Long Titles* make of the name the media manager suggests.')]
    private const string HAS_OPTION_NAME = 'The folder already has the name the options give it';

    #[SkipReason(when: '*Replace Special Characters* or *Shorten Long Titles* would give two titles of the run the same folder name in one folder, so both keep their own. The details name the other title\'s folder.', blocked: true)]
    private const string SAME_NEW_NAME = 'Another title of this run would get the same folder name';

    #[SkipReason(when: '*Shorten Long Titles* would cut the title, and the new folder name holds no ID tag that each media server showing the library reads, so a media server could match the shorter folder name to another series or movie. The folder keeps its name, and the details say how to add the ID.', blocked: true)]
    private const string NO_ID_TO_SHORTEN = 'The title is not shortened, because the folder name holds no ID a media server reads';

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

    /** The titles of the run that would share a new name, worked out before the first rename while an option changes names. */
    private SharedFolderNames $sharedNames;

    /**
     * What the media manager suggests for each title of the run, by the on-disk key of its folder,
     * read before the first rename while an option changes names, so a title is asked about once.
     *
     * @var array<string, Result<MediaManagerFolderSuggestion>>
     */
    private array $suggestions = [];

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
        private readonly TitleFolderNameOptions $nameOptions,
        private readonly KeptTitleFolderMove $folderMove,
        private readonly ShorterFolderNameId $shorterNameId,
        private readonly TaskDeadline $deadline,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
        $this->sharedNames = SharedFolderNames::none();
    }

    /**
     * Reads the name of every title of the run before the first folder is renamed, while an option
     * changes names, because two titles that would get the same name both keep their own. A title
     * whose folder keeps its name takes no part.
     */
    #[\Override]
    public function beforeRun(array $files, ?\Closure $report = null): void
    {
        $this->sharedNames = SharedFolderNames::none();
        $this->suggestions = [];
        if (!$this->nameOptions->any()) {
            return;
        }
        $titlePaths = [];
        foreach ($files as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            if ($titlePath !== '') {
                $titlePaths[PathNormalizer::onDiskKey($titlePath)] = $titlePath;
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
            $name = $given === null ? basename($titlePath) : $this->nameOptions->nameFor($given);
            if ($given !== null && $name !== basename($titlePath) && $this->noIdToShorten($titlePath, $name, $this->nameOptions->reasonFor($given), $context->type) === null) {
                $newPaths[$titlePath] = PathNormalizer::join(dirname($titlePath), $name);
            }
        }
        $this->sharedNames = SharedFolderNames::among($newPaths);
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
            $option = $keep->givenByOptions();
            $this->setOutcomes($batch, ProcessOutcome::unchanged(match (true) {
                $option !== null     => TaskSkip::of(self::GIVEN_BY_OPTION, option: $option),
                $keep->isShortened() => TaskSkip::of(self::SHORTENED),
                default              => TaskSkip::of(self::KEPT),
            }), $titlePath);
            return;
        }

        // The media manager moves every file of the folder, so each is checked for use before it
        // is asked, the files outside the run's selection included, and one in use defers the title.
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

        if ($this->nameOptions->any()) {
            $settled = $this->renameByOptions($renamer, $titlePath, $source, $context->type);
            if ($settled !== null) {
                $this->setOutcomes($batch, $settled['outcome'], $titlePath, $settled['newFolder']);
                return;
            }
        }

        $renamed = $renamer->renameTitleFolder($titlePath, $itemsForTitle)->log($this->resultHandler, __METHOD__);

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
        $unfinished = $this->askMediaServers($renamer, $rename, $titlePath);
        $this->setOutcomes($batch, (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTitlePathUpdated($rename->targetFolder))
            ->report($unfinished === '' ? $report : $report->withDetail(FileReportDetail::text('The media servers were not asked to scan the new folder. ' . $unfinished)))
            ->build(), $titlePath, $rename->targetFolder);
    }

    /**
     * Renames the title folder to the name the options make of the one the media manager suggests,
     * and answers the title's outcome with the folder's new name, or null when the options change
     * nothing in this title's name, so the media manager renames it as it does without them.
     *
     * The name is kept on purpose with the option that gave it, also when the folder has it
     * already, so a later run that has the option off does not give the suggested name back.
     *
     * @return array{outcome: ProcessOutcome, newFolder: ?string}|null
     */
    private function renameByOptions(MediaManagerFolderRenamer $renamer, string $titlePath, string $source, string $managerType): ?array
    {
        $suggested = $this->suggestions[PathNormalizer::onDiskKey($titlePath)] ?? $renamer->suggestTitleFolder($titlePath)->log($this->resultHandler, __METHOD__);
        if ($suggested->isNoOp() && $suggested->getFailureReason() === MediaManagerNoItemReason::HeldAtAnotherFolder) {
            return ['outcome' => self::heldElsewhere($source, $suggested->getMessage()), 'newFolder' => null];
        }
        if (!$suggested->isSuccess()) {
            $this->presenter->setShowItemPath(true);
            $failure = Result::commandFailure("The media manager did not rename the title folder\n" . $source)->withCause($suggested);
            $failure->log($this->resultHandler, __METHOD__);

            return ['outcome' => ProcessOutcome::failed()->withReport(FileReport::failure($failure)), 'newFolder' => null];
        }
        $suggestion = $suggested->getValue();
        if (!$suggestion->supported) {
            return ['outcome' => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FOLDER_FORMAT, manager: $source)), 'newFolder' => null];
        }
        if ($suggestion->holdsAnotherTitle()) {
            return ['outcome' => self::holdsAnotherTitle($source, $suggestion), 'newFolder' => null];
        }
        $given = $suggestion->suggestedFolder;
        if ($given === null) {
            return null;
        }
        $name = $this->nameOptions->nameFor($given);
        $other = $this->sharedNames->otherThan($titlePath);
        if ($other !== null) {
            return ['outcome' => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::SAME_NEW_NAME)
                ->withDetail(FileReportDetail::text(sprintf('This folder and the folder %s would both be named %s.', $other, $name)))), 'newFolder' => null];
        }
        $reason = $this->nameOptions->reasonFor($given);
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

            return ['outcome' => ProcessOutcome::unchanged(TaskSkip::of(self::HAS_OPTION_NAME)), 'newFolder' => null];
        }

        $noId = $this->noIdToShorten($titlePath, $name, $reason, $managerType);
        if ($noId !== null) {
            $advice = $this->shorterNameId->adviceFor(PathNormalizer::join(dirname($titlePath), $name), $managerType, $source);

            return ['outcome' => ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_ID_TO_SHORTEN)
                ->withDetail(FileReportDetail::text('The title folder keeps its name, because ' . $noId . '.' . ($advice === null ? '' : ' ' . $advice . '.')))), 'newFolder' => null];
        }

        $moved = $this->folderMove->move($titlePath, $name, $reason, $source, $dryRun, $this->runOptions->isAskConnectionsToRescan());
        if ($moved->keepsName()) {
            $this->presenter->setShowItemPath(true);

            return ['outcome' => ProcessOutcome::failed()->withReport(FileReport::summary('The title folder was not renamed')
                ->withDetail(FileReportDetail::text('The title folder keeps its name, because ' . rtrim($moved->keptReason, '.') . '.'))), 'newFolder' => null];
        }
        if ($dryRun) {
            return ['outcome' => ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would ask ' . $source . ' to rename the title folder')), 'newFolder' => $name];
        }

        return ['outcome' => new ProcessOutcomeBuilder()
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTitlePathUpdated($name))
            ->report(FileReport::summary('Asked ' . $source . ' to rename the title folder to ' . $name))
            ->build(), 'newFolder' => $name];
    }

    /**
     * Why Shorten Long Titles may not give the title folder the name `$name`, as
     * {@see ShorterFolderNameId} says, or null when it may or when the title is not cut in it.
     */
    private function noIdToShorten(string $titlePath, string $name, string $reason, string $managerType): ?string
    {
        return MediaTitleFolderChoice::cutsTheTitle($reason)
            ? $this->shorterNameId->missing(PathNormalizer::join(dirname($titlePath), $name), ConnectionTypes::find($managerType)?->libraryKind)
            : null;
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
     * Asks the media servers about the new folder once the media manager has moved it and this
     * host sees it there, and returns why they were not asked. A request sent while the old folder
     * is going makes Plex remove the title and add it again, without its added date and collections.
     *
     * The media manager is not asked, because the rename was its own.
     */
    private function askMediaServers(MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, string $titlePath): string
    {
        if (!$this->runOptions->isAskConnectionsToRescan() || !$this->libraryChangeBroadcaster->mediaServerTakesChanges($titlePath)) {
            return '';
        }
        $moved = $renamer->awaitTitleFolderMove($rename)->log($this->resultHandler, __METHOD__);
        if (!$moved->isSuccess()) {
            return $moved->getMessage();
        }
        $sameFolder = FileTransfer::isCaseOnlyRename($titlePath, $rename->newTitlePath);
        if ($sameFolder ? !is_dir(WindowsLongPath::forPhp($rename->newTitlePath)) : !$this->remoteRenameWait->untilSeen($titlePath, $rename->newTitlePath)) {
            return 'The media manager finished, and the folder is not at its new path.';
        }
        $this->libraryChangeBroadcaster->afterMediaManagerMovedFolder($titlePath, $rename->newTitlePath);

        return '';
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
