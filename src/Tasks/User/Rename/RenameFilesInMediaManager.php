<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\RenumberedItems;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NameTrades;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRunOptions;

#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'it did not rename every file', many: 'they did not rename every file')]
#[Task(
    key: 'cff71ed8',
    label: 'Rename Files in Media Manager',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    renamesOnly : true,
    description: 'Files are renamed to the names Sonarr or Radarr suggests, and the subtitles and other sidecars beside them follow.',
    changeVerb: 'renamed',
    icon: 'fa-signature',
    category: 'rename',
    defaults: [
        'skip_processed'           => false,
        'rescan_first'             => self::DEFAULT_RESCAN_FIRST,
        'strip_special_characters' => self::DEFAULT_STRIP_SPECIAL_CHARACTERS,
        'remove_repeated_year'     => self::DEFAULT_REMOVE_REPEATED_YEAR,
        self::OPTION_RENAME_SHORTENED => self::DEFAULT_RENAME_SHORTENED,
        LongNamesTaskOption::KEY   => LongNamesTaskOption::APP_SETTING,
        self::OPTION_CHOSEN_EPISODES => '',
        // This run is the rename, so a changed title never queues another one.
        'rename_in_media_manager'  => false,
    ],
    optionsSchema: [
        [
            'key'         => 'rescan_first',
            'type'        => 'checkbox',
            'label'       => 'Rescan Titles First',
            'description' => 'Sonarr or Radarr rescans each title before its names are read, a dry run included, so a file changed since its last scan gets a current name. A file whose languages changed without its size changing is skipped, because a rescan does not re-read it.',
        ],
        [
            'key'         => self::OPTION_RENAME_SHORTENED,
            'type'        => 'checkbox',
            'label'       => 'Rename Shortened Files',
            'description' => 'Files that Shorten Long Paths for Windows gave a shorter name are renamed to the names Sonarr or Radarr suggests too, which are usually their long names again. When the option is off, such a file is skipped, and Sonarr or Radarr is not asked to rename it. A file renamed since by anything else is no longer a shortened file.',
        ],
        [
            'key'         => 'strip_special_characters',
            'type'        => 'checkbox',
            'label'       => 'Replace Special Characters',
            'description' => 'Characters Windows does not allow in a name are removed from the suggested name. Tabularr then renames the file and Sonarr or Radarr rescans the title.',
            'folded'      => true,
        ],
        [
            'key'         => 'remove_repeated_year',
            'type'        => 'checkbox',
            'label'       => 'Remove Repeated Year',
            'description' => 'A release year that appears twice in a row, such as (2019) (2019), is kept once. Tabularr then renames the file and Sonarr or Radarr rescans the title.',
            'folded'      => true,
        ],
        LongNamesTaskOption::FIELD,
        [
            'key'         => self::OPTION_CHOSEN_EPISODES,
            'type'        => 'text',
            'label'       => 'Chosen Episodes',
            'description' => 'Sonarr moves each file to the episode chosen for it before the files are renamed, and files chosen as the parts of one episode get part endings. ' . NameMark::OPEN . 'Reorder Files' . NameMark::CLOSE . ' fills it in, and empty means an ordinary run.',
            'showInTaskPicker' => false,
            TaskPresetOptionsValidator::OF_ONE_RUN => true,
        ],
    ],
    offersUndo: true,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    // This run is the rename, so a "Rename in Media Managers" checkbox would be a control that
    // does nothing.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class RenameFilesInMediaManager extends AbstractMediaManagerRename implements RecordsMovesForUndoInterface
{
    public const string OPTION_RENAME_SHORTENED = 'rename_shortened';

    /** The episodes and parts Reorder Files chose, see {@see ChosenEpisodes}. */
    public const string OPTION_CHOSEN_EPISODES = 'chosen_episodes';

    #[SkipReason(when: '*Reorder Files* only: Sonarr did not move the files to the episodes chosen for them, so no file of the series is renamed. Its answer follows the reason.', blocked: true)]
    private const string NOT_MOVED = 'Sonarr did not move the files to the episodes chosen for them';

    #[SkipReason(when: 'Reorder Files only: Sonarr moved the file to the episode chosen for it and gives it no new name, because the name already is the one Sonarr gives that episode or Rename Episodes is unchecked in Sonarr\'s Media Management settings.')]
    private const string MOVED_KEPT_NAME = 'Sonarr moved the file to the episode chosen for it and kept its name';

    /** Whether the batch that runs moved files of its title in Sonarr, so Tabularr reads the title again after it. */
    private bool $moved = false;

    /** @var array<string, true> The files the batch moved, by path. */
    private array $movedPaths = [];

    public const bool DEFAULT_RENAME_SHORTENED = false;

    #[SkipReason(when: 'The file has the shorter name *Shorten Long Paths for Windows* gave it, and *Rename Shortened Files* is off, so Sonarr or Radarr is not asked to rename it.')]
    private const string SHORTENED = '*Shorten Long Paths for Windows* gave the file its name, which is kept';

    /** @var array<string, string> The files of this title that keep the name Shorten Long Paths for Windows gave them, by path. */
    private array $shortened = [];

    public const bool DEFAULT_RESCAN_FIRST = true;
    public const bool DEFAULT_STRIP_SPECIAL_CHARACTERS = false;
    public const bool DEFAULT_REMOVE_REPEATED_YEAR = false;

    public function __construct(
        Config                          $config,
        LoggerInterface                 $logger,
        ResultHandler                   $resultHandler,
        TitlePathResolver               $titlePathResolver,
        MediaManagerTitles              $titles,
        MediaManagerFileRenamers        $renamers,
        SidecarFiles                    $sidecarFiles,
        FileTransfer                    $fileTransfer,
        RemoteRenameWait                $remoteRenameWait,
        RenamedNameFitter               $renamedNameFitter,
        private readonly TaskRunOptions $taskRunOptions,
        StoppedMoveLibraryRows          $libraryRows,
        NameTrades                      $nameTrades,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly KeptOrderRepository $keptOrders,
        private readonly MediaManagerScanSyncs $scanSyncs,
        private readonly RenumberedItems $items,
        KeptFileRecords                 $fileRecords,
    ) {
        parent::__construct(
            $config,
            $logger,
            $resultHandler,
            $titlePathResolver,
            $titles,
            $renamers,
            $sidecarFiles,
            $fileTransfer,
            $remoteRenameWait,
            $renamedNameFitter,
            $libraryRows,
            $nameTrades,
            $fileRecords,
        );
    }

    /**
     * Reads which files of the title keep a name Shorten Long Paths for Windows gave them, unless
     * the run renames shortened files too. A record that cannot be read keeps nothing, so the run
     * renames as it did before such records were kept.
     */
    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->shortened = [];
        if (!$this->flag(self::OPTION_RENAME_SHORTENED, self::DEFAULT_RENAME_SHORTENED)) {
            $paths = array_values(array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch->getTaskRunFiles()));
            $found = $this->shortenedNames->shortenedAmong($paths)->log($this->resultHandler, __METHOD__);
            $this->shortened = $found->isSuccess() ? $found->getValue() : [];
        }
        parent::beforeBatch($batch);
    }

    /**
     * Moves the files to the episodes a person chose in Reorder Files, all in one Manual
     * Import, before the names are read, so each file gets the name of the episode chosen for it.
     */
    #[\Override]
    protected function beforePlanning(MediaManagerTitle $title, MediaManagerFileRenamer $renamer, array $files): ?TaskSkip
    {
        $this->moved = false;
        $this->movedPaths = [];
        $choices = $this->chosen();
        // Files chosen as the parts of one episode change episodes in Tabularr even where none moves in Sonarr.
        $this->moved = $choices->parts !== [];
        if ($choices->moves === []) {
            return null;
        }
        $moves = [];
        foreach ($files as $file) {
            $episodes = $choices->moves[$file->getMediaFileId() ?? 0] ?? null;
            if ($episodes !== null) {
                $moves[$file->getRealPath()] = $episodes;
            }
        }
        if ($moves === []) {
            return null;
        }
        // Sonarr's Manual Import deletes the subtitles and other files it knows of beside each file it
        // moves, and its next library scan ties the ones it finds to the video whose episode they name.
        $held = $this->holdSidecars(array_map(strval(...), array_keys($moves)))->log($this->resultHandler, __METHOD__);
        $done = $held->isFailure() ? $held : $renamer->moveToEpisodes($title, $moves)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            // Without an answer, Sonarr may still move the files, so the files beside them go on waiting.
            $this->releaseHeldSidecars($done->isRuntimeFailure());

            return TaskSkip::of(self::NOT_MOVED)->withDetail(FileReportDetail::output($done->getMessage()));
        }
        $this->moved = true;
        $this->movedPaths = array_fill_keys(array_map(strval(...), array_keys($moves)), true);

        return null;
    }

    #[\Override]
    protected function keptNameSkip(TaskRunFile $taskRunFile): TaskSkip
    {
        return isset($this->movedPaths[$taskRunFile->getRealPath()]) ? TaskSkip::of(self::MOVED_KEPT_NAME) : parent::keptNameSkip($taskRunFile);
    }

    #[\Override]
    protected function partGroups(array $files): array
    {
        $paths = [];
        foreach ($files as $file) {
            $paths[$file->getMediaFileId() ?? 0] = $file->getRealPath();
        }
        $groups = [];
        foreach ($this->chosen()->parts as $group) {
            $groupPaths = array_values(array_filter(array_map(static fn(int $fileId): ?string => $paths[$fileId] ?? null, $group), is_string(...)));
            if (count($groupPaths) > 1) {
                $groups[] = $groupPaths;
            }
        }

        return $groups;
    }

    #[\Override]
    protected function keepsItsName(TaskRunFile $taskRunFile, MediaManagerFileRename $rename): ?TaskSkip
    {
        $from = $this->shortened[$taskRunFile->getRealPath()] ?? null;

        return $from === null ? null : TaskSkip::of(self::SHORTENED)->withDetail(FileReportDetail::text('Its name was ' . $from . NameMark::fromStars(' before *Shorten Long Paths for Windows* shortened it.')));
    }

    /**
     * Forgets what Set Episode Order in Media Servers kept of a media server's read of the series
     * once a file of it was renamed, on every media server, because that read names the files by
     * their old names and would match no file of the series any more. The next look at the series
     * reads the server again.
     */
    #[\Override]
    protected function afterBatch(BatchContext $batch): void
    {
        parent::afterBatch($batch);
        $this->placeMovedFiles($batch);
        $this->readMovedTitleAgain();
        if (!$this->renamedAny()) {
            return;
        }
        $fileIds = array_values(array_filter(array_map(static fn(TaskRunFile $file): ?int => $file->getMediaFileId(), $batch->getTaskRunFiles()), is_int(...)));
        $this->keptOrders->forgetSeriesOf($fileIds)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Puts each file Sonarr moved, and each file chosen as a part of an episode, on its episode in
     * the library, as a rename to an episode order does, because a file's item keeps its episode
     * through a scan, and a name Sonarr kept still holds the old number. A part's item becomes that
     * part of the episode, as a library scan makes it when a part arrives, so Join Video Parts finds
     * the parts in the library.
     */
    private function placeMovedFiles(BatchContext $batch): void
    {
        if (!$this->moved) {
            return;
        }
        $numbers = $this->chosen()->numbers;
        foreach ($batch->getTaskRunFiles() as $file) {
            $fileId = $file->getMediaFileId() ?? 0;
            $number = $numbers[$fileId] ?? null;
            $group = array_find($this->chosen()->parts, static fn(array $group): bool => in_array($fileId, $group, true));
            if ($number !== null && (isset($this->movedPaths[$file->getRealPath()]) || $group !== null) && $number[1] > 0) {
                $this->items->place($fileId, $number[0], [$number[1]])->log($this->resultHandler, __METHOD__);
            }
            $part = $group === null ? false : array_search($fileId, $group, true);
            if (is_int($part)) {
                $this->items->asPart($fileId, $part + 1)->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Reads the title from Sonarr again once its files moved to other episodes, so Tabularr has each
     * file on the episode Sonarr has it on now, also when Sonarr kept every name.
     */
    private function readMovedTitleAgain(): void
    {
        $title = $this->resolvedTitle();
        if (!$this->moved || $title === null || $this->titlePath() === '') {
            return;
        }
        $sync = $this->scanSyncs->forType($title->type());
        if ($sync instanceof MediaManagerScanSync) {
            $sync->syncChangedTitles($title->type(), [$this->titlePath()]);
        }
    }

    private function chosen(): ChosenEpisodes
    {
        return ChosenEpisodes::fromText(Cast::toString($this->taskRunOptions->get(self::OPTION_CHOSEN_EPISODES, '')));
    }

    #[\Override]
    protected function rescanFirst(): bool
    {
        return $this->flag('rescan_first', self::DEFAULT_RESCAN_FIRST);
    }

    #[\Override]
    protected function adjustments(): MediaManagerRenameAdjustments
    {
        return new MediaManagerRenameAdjustments(
            $this->flag('strip_special_characters', self::DEFAULT_STRIP_SPECIAL_CHARACTERS),
            $this->flag('remove_repeated_year', self::DEFAULT_REMOVE_REPEATED_YEAR),
        );
    }

    /** A suggested name the fit shortens is written by the app, and Sonarr or Radarr then rescans. */
    #[\Override]
    protected function fitsLongNames(): bool
    {
        return true;
    }

    #[\Override]
    protected function longNameOverride(): ?LongNameMode
    {
        return LongNamesTaskOption::override($this->taskRunOptions);
    }

    private function flag(string $key, bool $default): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }
}
