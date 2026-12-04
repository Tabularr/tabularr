<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Lists the PHP processes on a Windows host without starting a program, for
 * {@see WindowsProcessTable}, which starts PowerShell only when this cannot answer.
 *
 * A row has the four fields the CIM query gives, under the same names, so one selection reads
 * both. {@see Kernel32ProcessTable} is the implementation, and a test gives a stand-in.
 */
interface WindowsProcessSource
{
    /**
     * The processes whose image name contains `php`, the process `$selfPid`, and any process
     * whose image name is `$binaryName`, or null when this host cannot be asked this way.
     *
     * @return list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}>|null
     */
    public function phpProcesses(int $selfPid, string $binaryName): ?array;
}
