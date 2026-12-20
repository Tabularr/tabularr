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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NameTrades;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;

#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'it did not rename every file', many: 'they did not rename every file')]
#[Task(
    key: 'b5c1ca5e',
    label: 'Rename Temporary Episode Titles',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    renamesOnly : true,
    description: 'Episode files whose file names hold a placeholder episode title, such as TBA, are renamed to the file name Sonarr now suggests.',
    changeVerb: 'renamed',
    icon: 'fa-heading',
    category: 'rename',
    defaults: [
        'skip_processed' => false,
        'placeholder_titles' => self::DEFAULT_PLACEHOLDER_TITLES,
        // This run is the rename, so a changed title never queues another one.
        'rename_in_media_manager' => false,
        LongNamesTaskOption::KEY => LongNamesTaskOption::APP_SETTING,
    ],
    optionsSchema: [
        [
            'key' => 'placeholder_titles',
            'type' => 'tag-input',
            'label' => 'Placeholder Episode Titles',
            'description' => 'A file whose file name holds one of these as a word after a space, such as Show - S01E05 - TBA - 1080p, is renamed. Capitals must match.',
        ],
        LongNamesTaskOption::FIELD,
    ],
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    // This run is the rename, so a "Rename in Media Managers" checkbox would be a control that
    // does nothing.
    hiddenSharedOptions: ['rename_in_media_manager', 'update_version_tag'],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series],
)]
class RenameTemporaryEpisodeNames extends AbstractMediaManagerRename
{
    /**
     * The titles Sonarr writes for an episode whose name is not known yet.
     *
     * @var list<string>
     */
    public const array DEFAULT_PLACEHOLDER_TITLES = ['TBA', 'TBD'];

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

    /** A placeholder title comes from Sonarr's metadata rather than the file, so no rescan helps. */
    #[\Override]
    protected function rescanFirst(): bool
    {
        return false;
    }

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

    #[\Override]
    protected function adjustments(): MediaManagerRenameAdjustments
    {
        return new MediaManagerRenameAdjustments();
    }

    /**
     * Whether a filename carries a placeholder as a whole word. It follows a space and comes
     * before a space, a dot, a bracket or a parenthesis, so `- TBA.mkv` matches and a word
     * that merely contains the placeholder, such as TBAR, does not.
     */
    #[\Override]
    protected function selects(TaskRunFile $taskRunFile): bool
    {
        $placeholders = $this->taskRunOptions->getList('placeholder_titles', self::DEFAULT_PLACEHOLDER_TITLES, false);
        foreach ($placeholders as $placeholder) {
            if (preg_match('/(?<=\s)' . preg_quote($placeholder, '/') . '(?=[\s.\[(]|$)/u', VisibleText::validUtf8($taskRunFile->getFileName())) === 1) {
                return true;
            }
        }

        return false;
    }
}
