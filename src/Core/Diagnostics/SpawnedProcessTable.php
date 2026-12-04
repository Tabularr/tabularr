<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Which processes this app is running and how big they are, read by running a command on a
 * host without `/proc`. {@see WindowsProcessTable} asks CIM, and {@see MacOsProcessTable}
 * asks `ps`. {@see AppMemoryProbe} reads one of them wherever {@see ProcessMemoryReader}
 * cannot read `/proc`.
 */
interface SpawnedProcessTable
{
    /** Whether this host can be asked at all. */
    public function isSupported(): bool;

    /**
     * Every process this app is running out of `$binDir`, plus the measuring process, keyed
     * by pid. An empty array means the host could not be asked.
     *
     * @param string $binDir  The absolute path of the app's bin/ directory.
     * @param int    $selfPid The measuring process, kept although it runs no bin script.
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    public function appProcesses(string $binDir, int $selfPid): array;

    /** How long one reading may stand in for the next, given what one costs to take. */
    public function readingSeconds(): int;
}
