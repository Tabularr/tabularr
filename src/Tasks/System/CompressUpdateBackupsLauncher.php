<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\PreUpdateBackupCompression;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues Compress Update Backups once an update has finished, or once Tabularr has started, when a
 * backup an update made waits in the backup folder to be compressed.
 *
 * `bin/migrate.php` calls {@see queueAfterUpdate()} after the last schema step and before it starts
 * the Background runner, and {@see CompressUpdateBackupsDuty} calls {@see queueAfterStart()} in the
 * runner's first pass for a copy that an earlier update left plain, so the compression runs as a
 * task a person sees on the Tasks page rather than as work in the process that migrated. The run
 * waits for the end of the startup wait, {@see SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS}
 * after the runner's first start, on its row, through {@see AfterStartupLauncher}, because the
 * person who waited on the update page opens Tabularr's pages next, and compressing a copy of the
 * whole database reads the disk for minutes. The runner's scheduling duty starts it once the wait
 * ends, and the wait survives a restart. Nothing is queued while `backups.compress` is off,
 * because the setting keeps every backup uncompressed, and nothing while no copy waits, so an
 * update that made no backup leaves no empty run in the history.
 */
final class CompressUpdateBackupsLauncher
{
    /** What the queued run works on, which its card on the Tasks page shows beside when it starts. */
    public const string TARGET_SUMMARY = 'Every backup made before an update that is not compressed yet.';

    public function __construct(
        private readonly PreUpdateBackupCompression $compression,
        private readonly Config                     $config,
        private readonly AfterStartupLauncher       $launcher,
        private readonly TaskRegistry               $taskRegistry,
        private readonly ResultHandler              $resultHandler,
    ) {}

    /** @return Result<bool> true when the task was queued */
    public function queueAfterUpdate(): Result
    {
        return $this->queue('*Compress Update Backups* queued after the update, to start once the startup wait ends.');
    }

    /** @return Result<bool> true when the task was queued */
    public function queueAfterStart(): Result
    {
        return $this->queue('*Compress Update Backups* queued after the start, because a backup from before an update is not compressed yet. It starts once the startup wait ends.');
    }

    /**
     * @param string $queuedLine The log line of a queued run, with its task name between stars.
     * @return Result<bool> true when the task was queued
     */
    private function queue(string $queuedLine): Result
    {
        if (!$this->config->settingBool('backups.compress')) {
            return Result::successWithBool(false, 'Backups are kept uncompressed, so the backup before the update is too.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->compression->waiting() === []) {
            return Result::successWithBool(false, 'No backup from before an update waits to be compressed.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $launched = $this->launcher->launch([
            'task_key'       => $this->taskRegistry->keyFor(CompressUpdateBackupsSystemTask::class),
            'trigger_source' => 'auto',
            'target_summary' => self::TARGET_SUMMARY,
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return $launched;
        }

        return Result::successWithBool(true, NameMark::fromStars($queuedLine), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
