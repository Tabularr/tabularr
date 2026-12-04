<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Models\Result;

/**
 * Starts one of {@see DesktopOpener}'s verbs on this machine.
 *
 * It is a seam rather than a method, because every verb the opener has starts a program on
 * somebody's screen and a test that reaches the opener has no way to stop it. The opener
 * decides the argv and nothing else, {@see ProcessDesktopSpawner} is the only
 * implementation that starts a process, and a test hands the opener one that records
 * instead. Without the seam the only honest test of a caller is one that never calls, and
 * the measured cost of getting that wrong is a suite that opens a file manager on the
 * machine running it and still reports green.
 */
interface DesktopSpawner
{
    /**
     * Starts the command and does not wait for it.
     *
     * @return Result<null>
     */
    public function spawn(CommandLine $command): Result;
}
