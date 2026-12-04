<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

/** Waits for what a child process writes. */
trait AwaitsProcessOutput
{
    /**
     * Waits until a child has written the marker, failing if it exits without it.
     *
     * On Windows `Process::waitUntil()` reads output inside `isRunning()` without showing it to
     * the predicate. A child that writes once and then waits has its marker lost for good, the
     * more often the busier the machine is.
     */
    private function awaitOutput(Process $process, string $marker): void
    {
        while (!str_contains($process->getOutput(), $marker)) {
            $process->checkTimeout();
            if (!$process->isRunning() && !str_contains($process->getOutput(), $marker)) {
                self::fail(sprintf(
                    'The child exited without writing "%s". Output: %s Error output: %s',
                    $marker,
                    $process->getOutput(),
                    $process->getErrorOutput(),
                ));
            }
            usleep(1000);
        }
    }
}
