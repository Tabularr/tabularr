<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Watches the tasks folder from the background runner, and never requires a file.
 *
 * Every {@see SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS} it compares each `.php`
 * file's size, modified time, and readability with the pass before, and hashes a file only when
 * one of them differs. The first pass hashes every file, because a file may have changed while
 * the runner was down. An On file whose hash left its approved fingerprint is switched off as
 * Changed at once. A new file, a changed file, a file the app may no longer or may again read, a
 * file that left the folder, and a file that returned start the detached check, so the runner
 * enqueues and never executes. Every pass also fails an On script that a built-in task's key or
 * name keeps out of the registry, which is how an upgrade that brings
 * such a task reaches it. While {@see ScriptTaskMasterSwitch} is off a pass reads no file and only
 * fails the queued runs of every script, and the first pass after it comes on hashes every file.
 */
final class ScriptTaskWatchDuty implements BackgroundDuty
{
    private ?float $lastTick = null;

    /** @var array<string, string>|null The stamp of each file, by name, at the last pass. */
    private ?array $stamps = null;

    public function __construct(
        private readonly HandFilledFolder $folder,
        private readonly ScriptTaskCatalog $catalog,
        private readonly ScriptTaskSwitch $switch,
        private readonly ScriptTaskProbeLauncher $launcher,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'script-task-watch';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(SettingsRegistry::SCRIPT_TASK_WATCH_INTERVAL_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();

        if (!$this->masterSwitch->isOn()) {
            $this->stamps = null;
            $this->switch->failEveryQueuedJob();

            return Result::success();
        }

        $stamps = $this->stamps();
        $changed = $this->stamps === null ? array_keys($stamps) : array_keys(array_diff_assoc($stamps, $this->stamps));
        $this->stamps = $stamps;

        $rows = [];
        foreach ($this->catalog->rows() as $row) {
            $rows[$row->fileName] = $row;
        }

        $needsCheck = false;
        foreach ($changed as $name) {
            $fingerprint = $this->folder->fingerprint($name);
            $sha256 = $fingerprint->isSuccess() ? $fingerprint->getValue() : null;
            $row = $rows[$name] ?? null;
            if ($sha256 !== null && $row?->state === ScriptTaskState::On && $row->approvedSha256 !== $sha256) {
                $this->switch->markChanged($name)->log($this->resultHandler, __METHOD__);
            }
            if ($row === null || !$row->answers($sha256)) {
                $needsCheck = true;
            }
        }
        foreach ($rows as $name => $row) {
            if ($row->state !== ScriptTaskState::Missing && !isset($stamps[$name])) {
                $needsCheck = true;
            }
        }

        if ($needsCheck) {
            $this->launcher->start()->log($this->resultHandler, __METHOD__);
        }
        $this->switch->failClashes()->log($this->resultHandler, __METHOD__);

        return Result::success();
    }

    #[Override]
    public function shutdown(): void {}

    /**
     * The size, modified time, and readability of each `.php` file the folder holds, by name. A
     * file the folder cannot resolve has one stamp while the app may not read it.
     *
     * @return array<string, string>
     */
    private function stamps(): array
    {
        $stamps = [];
        foreach ($this->folder->names() as $name) {
            if (preg_match('/\.php$/iD', $name) !== 1) {
                continue;
            }
            $path = $this->folder->resolve($name);
            if ($path->isFailure()) {
                $stamps[$name] = 'unreadable';
                continue;
            }
            $file = $path->getValue();
            clearstatcache(true, $file);
            $stamps[$name] = @filesize($file) . ':' . @filemtime($file) . ':' . (is_readable($file) ? 'readable' : 'unreadable');
        }

        return $stamps;
    }
}
