<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseCompaction;
use App\Core\Process\ProgramReplacement;

/**
 * Whether Tabularr starts no work now, and why: a package replaces the program's files, or a
 * database is compacted. The queue, the background runner, what starts the runner, and the calls
 * of other apps all ask here, so all of them wait for the same reasons and end their wait together.
 */
final readonly class WorkPause
{
    /** @param string $sapi How PHP runs here, `PHP_SAPI` outside a test. */
    public function __construct(
        private DatabaseCompaction $compaction = new DatabaseCompaction(),
        private ProgramReplacement $replacement = new ProgramReplacement(),
        private string $sapi = PHP_SAPI,
    ) {}

    public function reason(): ?WorkPauseReason
    {
        return match (true) {
            $this->replacement->isUnderWay() => WorkPauseReason::ProgramReplacement,
            $this->compaction->isUnderWay()  => WorkPauseReason::DatabaseCompaction,
            default                          => null,
        };
    }

    /**
     * Whether a request can write to the main database now, and to runtime.db too when `$runtimeToo`. It waits for the
     * compaction of that database as {@see waitForCompaction()} does, and not for the steps that hold neither.
     */
    public function takesWrites(bool $runtimeToo): bool
    {
        return $this->sapi === 'cli'
            ? $this->compaction->waitUntilOver()
            : $this->compaction->waitForWrites($runtimeToo, SettingsRegistry::WEB_COMPACTION_WAIT_SECONDS);
    }

    /** Whether the process `$pid` is the one that compacts a database now. */
    public function isCompactedBy(int $pid): bool
    {
        return $this->compaction->isRunBy($pid);
    }

    /** Whether a compaction ended within the last `$seconds`, so a process that waited for it may not have written yet. */
    public function compactionEndedWithin(int $seconds): bool
    {
        return $this->compaction->endedWithin($seconds);
    }

    /**
     * Waits until no database is compacted and says whether none is.
     *
     * A process on the command line waits for as long as that takes. A web request waits only at the
     * beginning of a compaction, {@see SettingsRegistry::WEB_COMPACTION_WAIT_SECONDS}, because one
     * that waited for minutes would hold a web worker, of which a small machine has two, and every
     * page would wait behind it.
     */
    public function waitForCompaction(): bool
    {
        return $this->sapi === 'cli'
            ? $this->compaction->waitUntilOver()
            : $this->compaction->waitWhileYoungerThan(SettingsRegistry::WEB_COMPACTION_WAIT_SECONDS);
    }
}
