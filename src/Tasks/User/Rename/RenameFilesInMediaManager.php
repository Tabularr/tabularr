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
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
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
use App\Tasks\Execution\TaskRunOptions;

#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its files were not renamed', many: 'their files were not renamed')]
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
    ],
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    // This run is the rename, so a "Rename in Media Managers" checkbox would be a control that
    // does nothing.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
)]
class RenameFilesInMediaManager extends AbstractMediaManagerRename
{
    public const string OPTION_RENAME_SHORTENED = 'rename_shortened';

    public const bool DEFAULT_RENAME_SHORTENED = false;

    #[SkipReason(when: 'The file has the shorter name *Shorten Long Paths for Windows* gave it, and *Rename Shortened Files* is off, so Sonarr or Radarr is not asked to rename it.')]
    private const string SHORTENED = 'Shorten Long Paths for Windows gave the file its name, which is kept';

    /** @var array<string, string> The files of this title that keep the name Shorten Long Paths for Windows gave them, by path. */
    private array $shortened = [];

    #[SkipReason(when: 'A person chose, in *Compare Episodes*, another episode for the file than the one Sonarr has it under, and Sonarr\'s new name names Sonarr\'s episode, so the file keeps its name until it is moved to the chosen episode in Sonarr\'s *Manage Episodes*.')]
    private const string ANOTHER_EPISODE = 'A person chose another episode for the file than the one Sonarr has it under, so it keeps its name';

    /** @var array<string, string> The episode a person chose for each file of this title that Sonarr has under another, by path. */
    private array $chosen = [];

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
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly EpisodeMapRepository $episodeMap,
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
        $this->chosen = [];
        parent::beforeBatch($batch);
        $paths = array_values(array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch->getTaskRunFiles()));
        // Read when the run starts, because a person may choose a file's episode while the run waits in the queue.
        $chosen = $this->episodeMap->chosenAmong($paths)->log($this->resultHandler, __METHOD__);
        $this->chosen = $chosen->isSuccess() ? $chosen->getValue() : [];
        if ($this->flag(self::OPTION_RENAME_SHORTENED, self::DEFAULT_RENAME_SHORTENED)) {
            return;
        }
        $found = $this->shortenedNames->shortenedAmong($paths)->log($this->resultHandler, __METHOD__);
        $this->shortened = $found->isSuccess() ? $found->getValue() : [];
    }

    #[\Override]
    protected function keepsItsName(TaskRunFile $taskRunFile, MediaManagerFileRename $rename): ?TaskSkip
    {
        $chosen = $this->chosen[$taskRunFile->getRealPath()] ?? null;
        $newName = basename(str_replace('\\', '/', $rename->newPath));
        // Sonarr's name for a file a person moved to the chosen episode names that episode, as Rename in Sonarr's dialog checks it.
        if ($chosen !== null && !EpisodeMatchRun::sameEpisodeName($chosen, EpisodeMatchRun::titleText($newName))) {
            return TaskSkip::of(self::ANOTHER_EPISODE)->withDetail(FileReportDetail::text('The file holds ' . $chosen . ', and Sonarr would name it ' . $newName . '.'));
        }
        $from = $this->shortened[$taskRunFile->getRealPath()] ?? null;

        return $from === null ? null : TaskSkip::of(self::SHORTENED)->withDetail(FileReportDetail::text('Its name was ' . $from . ' before Shorten Long Paths for Windows shortened it.'));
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
