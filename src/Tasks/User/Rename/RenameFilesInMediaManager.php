<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNameMode;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;

#[Task(
    key: 'cff71ed8',
    label: 'Rename Files in Media Manager',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    renamesOnly : true,
    description: 'Files are renamed to the names Sonarr or Radarr suggests, and the subtitles and other sidecars beside them follow.',
    changeVerb: 'renamed',
    icon: 'fa-tag',
    category: 'rename',
    defaults: [
        'skip_processed'           => false,
        'rescan_first'             => self::DEFAULT_RESCAN_FIRST,
        'strip_special_characters' => self::DEFAULT_STRIP_SPECIAL_CHARACTERS,
        'remove_repeated_year'     => self::DEFAULT_REMOVE_REPEATED_YEAR,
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
