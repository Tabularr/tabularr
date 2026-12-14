<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\PreUpdateBackupCompression;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues Compress Update Backups once an update has finished, when a backup the update made waits
 * in the backup folder to be compressed.
 *
 * `bin/migrate.php` calls it after the last schema step and before it starts the Background
 * runner, whose first pass starts every queued run at once, so the compression runs as a task a
 * person sees on the Tasks page rather than as work in the process that migrated. The launch is
 * deferred, because that process has no page waiting for the run, and the runner's start is what
 * drains the queue. Nothing is queued while `backups.compress` is off, because the setting keeps
 * every backup uncompressed, and nothing while no copy waits, so an update that made no backup
 * leaves no empty run in the history.
 */
final class CompressUpdateBackupsLauncher
{
    public function __construct(
        private readonly PreUpdateBackupCompression $compression,
        private readonly Config                     $config,
        private readonly TaskHandler                $taskHandler,
        private readonly TaskRegistry               $taskRegistry,
        private readonly ResultHandler              $resultHandler,
    ) {}

    /** @return Result<bool> true when the task was queued */
    public function queueAfterUpdate(): Result
    {
        if (!$this->config->settingBool('backups.compress')) {
            return Result::successWithBool(false, 'Backups are kept uncompressed, so the backup before the update is too.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->compression->waiting() === []) {
            return Result::successWithBool(false, 'No backup from before an update waits to be compressed.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->taskHandler->launchDeferred([
            'task_key'       => $this->taskRegistry->keyFor(CompressUpdateBackupsSystemTask::class),
            'trigger_source' => 'auto',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return $launched;
        }

        return Result::successWithBool(true, 'Compress Update Backups queued after the update.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
