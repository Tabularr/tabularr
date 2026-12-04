<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * The processes a test run started and that are still alive, and a way to end one.
 *
 * {@see WindowsProcessJob} reads them from a job object. {@see LeakedProcessSweep} decides
 * which of them a test left behind.
 */
interface ProcessJob
{
    /**
     * The ids of the live processes in the job, the test runner itself left out.
     *
     * @return list<int>
     */
    public function members(): array;

    /**
     * Ends the process at once and says what it was, such as its executable's path, or null
     * when it had already exited.
     */
    public function end(int $pid): ?string;
}
