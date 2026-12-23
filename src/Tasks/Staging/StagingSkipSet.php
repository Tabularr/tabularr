<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Tasks\Batch\Results\FileReport;

/**
 * The files one task passes over because of staging, read once per run: those whose output
 * waits in Staged Files, those whose output from another task waits when this task changes
 * files, and those the user rejected with Skip on later runs.
 *
 * Neither skip depends on Skip Processed Files, because the user decided each file by name.
 * `rejectedOn` holds each rejection's date as the reason shows it.
 */
final readonly class StagingSkipSet
{
    /**
     * @param array<int, true> $staged
     * @param array<int, string> $rejectedOn
     * @param array<int, string> $stagedByOtherTask the name of the other task whose output waits, by file ID
     */
    public function __construct(
        private array $staged = [],
        private array $rejectedOn = [],
        private array $stagedByOtherTask = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->staged === [] && $this->rejectedOn === [] && $this->stagedByOtherTask === [];
    }

    /**
     * The name of the task whose output waits for this file, an empty string when it is this task's
     * own, or null when none waits, so the run's line says why its files were skipped.
     */
    public function waitingFor(int $mediaFileId): ?string
    {
        return isset($this->staged[$mediaFileId]) ? '' : $this->stagedByOtherTask[$mediaFileId] ?? null;
    }

    /** Why the task skips this file, or null when staging gives it no reason to. */
    public function reportFor(int $mediaFileId): ?FileReport
    {
        if (isset($this->staged[$mediaFileId])) {
            return FileReport::summary(FileReport::REASON_STAGED);
        }
        if (isset($this->stagedByOtherTask[$mediaFileId])) {
            return FileReport::summary(sprintf(FileReport::REASON_STAGED_BY_OTHER_TASK, $this->stagedByOtherTask[$mediaFileId]))
                ->withCode(FileReport::CODE_STAGED_BY_OTHER_TASK);
        }
        if (isset($this->rejectedOn[$mediaFileId])) {
            return FileReport::summary(sprintf('Rejected on %s, so this task skips it', $this->rejectedOn[$mediaFileId]))
                ->withCode(FileReport::CODE_REJECTED);
        }

        return null;
    }
}
