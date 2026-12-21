<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;

/**
 * The macOS half of which processes this app is running and how big they are, which
 * {@see ProcessMemoryReader} answers from `/proc` on Linux.
 *
 * macOS has no `/proc`, so without this table the memory widget fell back to this PHP
 * thread's own arena and read 16 MB for a server whose FrankenPHP process held 146 MB. The
 * resident size it gives stands only for a process whose physical footprint cannot be read, which
 * {@see AppMemoryProbe} asks {@see ProcessMemoryReader} for.
 * `ps -ax -o pid=,rss=,command=` gives the pid, the resident size in KiB and the command
 * line in one call. Measured on an M2 under macOS 27, from an ad-hoc signed FrankenPHP as the
 * server runs it: 704 rows in 23 ms. The ancestry filter that empties `netstat` there, which
 * {@see MacOsPortListenerTable} describes, does not touch `ps`, which listed every row.
 *
 * `ps` prints the arguments unquoted, as Linux's `cmdline` does once its NULs are spaces, so
 * {@see AppProcessCommandLine} matches a spaced install path the same way on both.
 */
final class MacOsProcessTable implements SpawnedProcessTable
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly CommandOutputReader $reader,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function isSupported(): bool
    {
        return $this->platform === HostPlatform::MacOs;
    }

    /** @return array<int, array{cmdline: string, bytes: int}> */
    public function appProcesses(string $binDir, int $selfPid): array
    {
        if (!$this->isSupported()) {
            return [];
        }

        $output = $this->reader->read(CommandLine::create('ps')->with('-ax', '-o', 'pid=,rss=,command='));
        if ($output->isFailure()) {
            // The widget's fallback row already says other processes could not be measured.
            return [];
        }

        return $this->parse($output->getValue(), $binDir, $selfPid);
    }

    /** About ten readings a minute at 23 ms each, while the panel re-reads every five seconds. */
    public function readingSeconds(): int
    {
        return SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_MACOS;
    }

    /**
     * Picks this app's rows out of a `ps` table. It is public so a captured table can be
     * tested on any host.
     *
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    public function parse(string $table, string $binDir, int $selfPid): array
    {
        $found = [];
        foreach (explode("\n", $table) as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $line, $m) !== 1) {
                continue;
            }

            $pid = (int) $m[1];
            $cmdline = trim($m[3]);
            if ($pid < 1 || ($pid !== $selfPid && !AppProcessCommandLine::runsAppScript($cmdline, $binDir))) {
                continue;
            }

            $found[$pid] = ['cmdline' => $cmdline, 'bytes' => (int) $m[2] * 1024];
        }

        return $found;
    }
}
