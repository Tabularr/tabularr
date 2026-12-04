<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Utils\ProcessUtils;
use App\Library\Files\OwedTrashRecord;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * Whether the move an owed trash record names is over, so the record may be settled from the
 * disk.
 *
 * It is over once the process that moved the file is gone, which a process id another program
 * took since is too, or once the run it worked for ended or no longer exists. A worker drains
 * many runs, so its process outlives each one. A record of no run, written by a web process
 * that lives on, is over after {@see SettingsRegistry::OWED_TRASH_RECORD_UNOWNED_SECONDS}.
 */
class OwedTrashRecordOwners
{
    /** @var array<int, bool> Whether each process id answered, asked once per instance. */
    private array $alive = [];

    /** @var array<int, string|null> Each live process's start mark, read once per instance. */
    private array $marks = [];

    /**
     * @param (\Closure(int): bool)|null $isAlive {@see ProcessUtils::isAlive()} outside a test.
     * @param (\Closure(int): ?string)|null $startMarkOf {@see ProcessUtils::startMarkOf()} outside a test.
     */
    public function __construct(
        private readonly ?\Closure $isAlive = null,
        private readonly ?\Closure $startMarkOf = null,
    ) {}

    public function isOver(OwedTrashRecord $record, int $now): bool
    {
        if (!$this->ownerLives($record->ownerPid, $record->ownerStart)) {
            return true;
        }
        if ($record->jobId > 0) {
            return $record->runStatus === null || (JobLifecycle::tryFrom($record->runStatus)?->isTerminal() ?? false);
        }
        $created = strtotime($record->createdAt . ' UTC');

        return $created !== false && $now - $created > SettingsRegistry::OWED_TRASH_RECORD_UNOWNED_SECONDS;
    }

    private function ownerLives(int $pid, string $start): bool
    {
        if ($pid < 1) {
            return false;
        }
        $this->alive[$pid] ??= ($this->isAlive ?? ProcessUtils::isAlive(...))($pid);
        if (!$this->alive[$pid]) {
            return false;
        }
        if ($start === '') {
            return true;
        }
        if (!array_key_exists($pid, $this->marks)) {
            $this->marks[$pid] = ($this->startMarkOf ?? ProcessUtils::startMarkOf(...))($pid);
        }
        $mark = $this->marks[$pid];

        // A mark this platform cannot read now says nothing, so the process counts as alive.
        return $mark === null || $mark === $start;
    }
}
