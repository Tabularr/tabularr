<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues a Rename Files in Media Manager run for files that just changed.
 *
 * Only a media manager whose type {@see MediaManagerFileRenamers} serves suggests names, so a
 * title no such media manager owns is left alone. The queued run shows in the task monitor
 * with its own log. It never queues another rename, because the rename tasks pin
 * `rename_in_media_manager` off. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
class MediaManagerRenameLauncher
{
    public function __construct(
        private readonly MediaManagerPathContexts $pathContexts,
        private readonly MediaManagerFileRenamers $renamers,
        private readonly TaskHandler              $taskHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * Queues the rename of the files a run changed in one title. The run rescans first, so it
     * reads the names after the change.
     *
     * @param list<string> $files The changed files, at their paths after the change.
     * @return Result<mixed> A no-op when the title has no Sonarr or Radarr to ask.
     */
    public function launch(string $titlePath, array $files): Result
    {
        if ($files === []) {
            return Result::noOp('No file of "' . LogText::path($titlePath) . '" changed.', LogLevel::Debug);
        }

        $context = $this->pathContexts->contextFor($titlePath);
        if ($context === null || $this->renamers->forType($context->type) === null) {
            return Result::noOp('No Sonarr or Radarr owns "' . LogText::path($titlePath) . '", so nothing is renamed.', LogLevel::Debug);
        }

        return $this->queue($files, [
            'rescan_first'              => true,
            'ask_connections_to_rescan' => true,
        ]);
    }

    /**
     * Queues the rename of files whose Sonarr or Radarr record was just edited. The names
     * come from the record, which already holds the edit, so the run does not rescan first.
     *
     * @param list<string> $files
     * @return Result<mixed> A no-op when no file is given.
     */
    public function launchAfterRecordEdit(array $files): Result
    {
        if ($files === []) {
            return Result::noOp('No edited file has a Sonarr or Radarr record.', LogLevel::Debug);
        }

        return $this->queue($files, ['rescan_first' => false]);
    }

    /**
     * @param list<string> $files
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function queue(array $files, array $options): Result
    {
        return $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(RenameFilesInMediaManager::class),
            'target_paths'   => array_values(array_unique($files)),
            'trigger_source' => 'auto',
            'options'        => $options,
        ]);
    }
}
