<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Tasks\Batch\Results\FileReport;

/**
 * The files one task passes over because of staging, read once per run: those whose output
 * waits in Staged Files, and those the user rejected with Skip on later runs.
 *
 * Neither skip depends on Skip Processed Files or Allow Unconfirmed Cuts, because the user decided each file by
 * name. `rejectedOn` holds each rejection's date as the reason shows it.
 */
final readonly class StagingSkipSet
{
    /**
     * @param array<int, true> $staged
     * @param array<int, string> $rejectedOn
     */
    public function __construct(
        private array $staged = [],
        private array $rejectedOn = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->staged === [] && $this->rejectedOn === [];
    }

    /** Why the task skips this file, or null when staging gives it no reason to. */
    public function reportFor(int $mediaFileId): ?FileReport
    {
        if (isset($this->staged[$mediaFileId])) {
            return FileReport::summary(FileReport::REASON_STAGED);
        }
        if (isset($this->rejectedOn[$mediaFileId])) {
            return FileReport::summary(sprintf('Rejected on %s, so this task skips it', $this->rejectedOn[$mediaFileId]))
                ->withCode(FileReport::CODE_REJECTED);
        }

        return null;
    }
}
