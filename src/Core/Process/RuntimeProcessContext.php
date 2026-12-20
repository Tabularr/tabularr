<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Holds the mutable per-run state shared across services within one process, which is the name of
 * the task or processor driving the current batch run, the run's number, and whether it asks
 * connections to rescan.
 *
 * {@see \App\Tasks\Batch\Processors\BatchProcessor} sets the name at the start of a run, and
 * {@see \App\Library\Cleanup\TrashPathProvider} reads it for {@see \App\Library\Cleanup\TrashFolder::ofTheRun()}, so the services a
 * batch run calls put what they move to the trash under `{trash root}/{MainProcessName}/`. Outside a
 * batch run the name is empty, and the trash refuses a move that passes it, so a web request or
 * a system task names its own task's folder instead. It lives here rather than on
 * {@see \App\Config\Config}, which would make an otherwise immutable config object a runtime
 * message bus.
 *
 * The number and the choice are written down with what a rename leaves unfinished, see
 * {@see \App\Library\Rename\OwedRenameNote}, so what finishes it later names the run and asks
 * connections as the run would have. Outside a batch run the number is 0.
 *
 * The DI container resolves it as a shared instance, so the writer and the reader see the
 * same value within a process.
 */
final class RuntimeProcessContext
{
    private string $mainProcessName = '';

    private int $jobId = 0;

    private bool $asksConnections = true;

    private ?string $processToken = null;

    /** Begins the batch run `$jobId`, 0 for one without a job, which asks connections to rescan or does not. */
    public function beginRun(int $jobId, bool $asksConnections): void
    {
        $this->jobId = $jobId;
        $this->asksConnections = $asksConnections;
    }

    public function endRun(): void
    {
        $this->beginRun(0, true);
    }

    public function jobId(): int
    {
        return $this->jobId;
    }

    public function asksConnections(): bool
    {
        return $this->asksConnections;
    }

    public function getMainProcessName(): string
    {
        return $this->mainProcessName;
    }

    public function setMainProcessName(string $mainProcessName): void
    {
        $this->mainProcessName = $mainProcessName;
    }

    /**
     * Runs `$work` under another task's name and gives the run its own name back afterwards,
     * even when `$work` throws, so a later file of the same run goes to the run's own folder.
     * Accept on the Staged Files page installs this way under the task that staged the output,
     * so the original it replaces goes to that task's trash folder.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function actingFor(string $mainProcessName, callable $work): mixed
    {
        $own = $this->mainProcessName;
        $this->mainProcessName = $mainProcessName;
        try {
            return $work();
        } finally {
            $this->mainProcessName = $own;
        }
    }

    /**
     * A stable per-process token that isolates this process's temporary files from any other
     * process working the same media file at the same time.
     *
     * It is constant within a process, so a temp file's creator and its cleanup compute the
     * same path, and distinct across processes, so two concurrent workers neither collide on
     * nor delete each other's temp files. It defaults to the OS PID, with a random fallback
     * for the case where getmypid() is unavailable.
     */
    public function getProcessToken(): string
    {
        if ($this->processToken === null) {
            $pid = getmypid();
            $this->processToken = $pid !== false ? (string) $pid : bin2hex(random_bytes(6));
        }

        return $this->processToken;
    }

    /** A test seam that pins the process token to a known value. */
    public function setProcessToken(string $processToken): void
    {
        $this->processToken = $processToken;
    }
}
