<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\System\LibraryListExportSystemTask;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Tasks\System\WatchHistorySaveSystemTask;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AcceptStagedOutput;

/**
 * The keys of the tasks the browser names, by role. The layout renders the map as
 * `#task-keys`, and `dom.js` reads it, so JavaScript spells no key and a role names a
 * concept that no rename touches.
 */
final class TaskKeyRoles
{
    /** @var array<string, string|list<string>>|null */
    private ?array $map = null;

    public function __construct(private readonly TaskRegistry $taskRegistry) {}

    /** @return array<string, string|list<string>> */
    public function map(): array
    {
        return $this->map ??= [
            'libraryScan'        => $this->taskRegistry->scanKeyFor('scan'),
            'scanFamily'         => array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $this->taskRegistry->scanFamily()),
            'acceptStaged'       => $this->taskRegistry->keyFor(AcceptStagedOutput::class),
            'editTracks'         => $this->taskRegistry->keyFor(EditTracks::class),
            'installExternalTools' => $this->taskRegistry->keyFor(InstallExternalToolsSystemTask::class),
            'updateCheck'        => $this->taskRegistry->keyFor(UpdateCheckSystemTask::class),
            'installUpdate' => $this->taskRegistry->keyFor(InstallUpdateSystemTask::class),
            'clearConnectionData' => $this->taskRegistry->keyFor(\App\Tasks\System\ConnectionDataClearSystemTask::class),
            'measureFolderSizes' => $this->taskRegistry->keyFor(MeasureFolderSizesSystemTask::class),
            'fileCleanup'        => $this->taskRegistry->keyFor(FileCleanupSystemTask::class),
            'backUpDatabase'     => $this->taskRegistry->keyFor(BackUpDatabaseSystemTask::class),
            'databaseOptimize'   => $this->taskRegistry->keyFor(DatabaseOptimizeSystemTask::class),
            'createSupportExport' => $this->taskRegistry->keyFor(CreateSupportExportSystemTask::class),
            'supportLogsExport'  => $this->taskRegistry->keyFor(SupportLogsExportSystemTask::class),
            'libraryListExport'  => $this->taskRegistry->keyFor(LibraryListExportSystemTask::class),
            'watchHistorySave'   => $this->taskRegistry->keyFor(WatchHistorySaveSystemTask::class),
            'watchHistoryRestore' => $this->taskRegistry->keyFor(WatchHistoryRestoreSystemTask::class),
            'setEpisodeOrder'    => $this->taskRegistry->keyFor(SetEpisodeOrderSystemTask::class),
            'deleteTitle'        => $this->taskRegistry->keyFor(\App\Tasks\User\Manage\DeleteTitle::class),
        ];
    }

    /** The key of the task with this role, or an empty string for an unknown role. */
    public function key(string $role): string
    {
        $key = $this->map()[$role] ?? '';
        return is_string($key) ? $key : '';
    }
}
