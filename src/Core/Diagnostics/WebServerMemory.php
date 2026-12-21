<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\AppDataRoot;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessBootLatch;

/**
 * The memory of the web server process as a whole, read from another process, such as the
 * background runner that sends the idle release.
 *
 * Every web worker is a thread of the one web server process, so a worker can say what is its own
 * only of its PHP memory, and the memory a release gives back to the system is the process's.
 * The process is the one whose ID {@see ProcessBootLatch} records, because the web server claims
 * that marker when it logs its startup banner. On Linux the figure is the process's proportional
 * set size from `/proc/<pid>/smaps_rollup`, which a process of the same user may read, and on
 * Windows it is the working set of the FrankenPHP process that runs the server with this data
 * root's Caddyfile, through {@see Kernel32ProcessTable} in production. On macOS it is the
 * process's physical footprint, which {@see ProcessMemoryReader} reads where there is no `/proc`.
 * A process that cannot be read gives null, and the caller says its memory is unknown.
 */
class WebServerMemory
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly ProcessBootLatch     $bootLatch,
        private readonly ProcessMemoryReader  $processMemoryReader,
        private readonly WindowsProcessSource $processTable,
        ?HostPlatform                         $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The web server's memory now, or null when it cannot be read here.
     *
     * @return array{bytes: int, metric: MemoryMetric}|null
     */
    public function read(): ?array
    {
        if ($this->platform->isWindows()) {
            return $this->readWindows();
        }
        $pid = $this->bootLatch->claimedPid();

        return $pid === null ? null : $this->processMemoryReader->read($pid);
    }

    /** @return array{bytes: int, metric: MemoryMetric}|null */
    private function readWindows(): ?array
    {
        // The server of this data root is the one started with its Caddyfile, because a
        // computer can run another Tabularr's server beside it.
        $caddyfile = self::comparable(AppDataRoot::caddyfilePath());
        $self = getmypid();
        foreach ($this->processTable->phpProcesses($self === false ? 0 : $self, 'frankenphp.exe') ?? [] as $process) {
            $commandLine = self::comparable((string) $process['CommandLine']);
            if (preg_match('/\\brun\\s+--config\\b/', $commandLine) === 1 && str_contains($commandLine, $caddyfile)) {
                return ['bytes' => $process['WorkingSetSize'], 'metric' => MemoryMetric::Rss];
            }
        }

        return null;
    }

    /**
     * A Windows path or command line in one case and with one kind of slash, to compare, because
     * Windows paths ignore case, letters beyond ASCII included.
     */
    private static function comparable(string $text): string
    {
        return mb_strtolower(str_replace('/', '\\', $text), 'UTF-8');
    }
}
