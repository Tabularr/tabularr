<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Diagnostics\HostResources;
use App\Core\Utils\ByteFormatter;

/**
 * Says on Settings, Status that the server has less memory than Tabularr needs, before a run dies
 * of it.
 *
 * Tabularr needs at least 1 GB, which is measured. On Debian 13 with 2 cores and no swap, a first
 * library scan of 2,000 videos failed with 512 MB of memory, because Linux ended a Tabularr process,
 * while with 1 GB a scan, a move, and the Undo of 55,000 files finished, with 66 MB left at the least,
 * and with 42 MB under a service limited to 1 GB. With nothing running, the web server holds about
 * 213 MB and the background runner 131 MB. See docs/PACKAGING.md "Give it at least 1 GB".
 *
 * A container or service limit reads exactly what was set, so it warns below 1 GB, and its sentence
 * names the limit, which a person can raise where it is set. A machine's own memory reads a little
 * less than its size, 960 MB on a guest of 1 GB, so it warns below {@see MACHINE_WARNS_BELOW_MB}, and
 * its sentence says what happens, because there is no field to raise it in. A limit above the
 * machine's memory limits nothing, so the machine is what the row names then.
 *
 * It is a row rather than a log line because the platform may not say so: under a 128 MiB cap the
 * worker was killed and `docker inspect` reported `OOMKilled=false`, because the cgroup killed a child
 * process rather than PID 1. The row's help says this, and the warning holds the problem and its fix.
 *
 * The threshold is not {@see \App\Config\SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB}, the
 * smallest memory limit PHP gets in one worker, which is another figure.
 *
 * It is cheap and non-throwing, as {@see HealthCheck} requires: two small `/proc` and `/sys`
 * reads, with no process, socket or query.
 */
final class MemoryCeilingHealthCheck implements HealthCheck
{
    /** What Tabularr needs, in MB, which a container or service limit is compared with. */
    public const int NEEDED_MB = 1024;

    /** Below what a machine's own memory warns, in MB, because a machine of 1 GB reads a little less. */
    public const int MACHINE_WARNS_BELOW_MB = 900;

    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'memory-ceiling-undercuts-tasks';

    public function __construct(
        private readonly HostResources $hostResources,
        private readonly ByteFormatter $byteFormatter,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $machine = $this->hostResources->totalMemoryBytes();
        $limit = $this->hostResources->cgroupMemoryLimitBytes();
        $limited = $limit !== null && ($machine === null || $limit < $machine);
        $found = $limited ? $limit : $machine;
        if ($found === null || $found >= ($limited ? self::NEEDED_MB : self::MACHINE_WARNS_BELOW_MB) * 1048576) {
            return [];
        }
        $amount = $this->byteFormatter->formatRounded($found);

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'Less memory than Tabularr needs',
                message: $limited
                    ? 'Tabularr\'s container or service is limited to ' . $amount . ' of memory, and Tabularr needs at least 1 GB. Raise the memory limit where it is set.'
                    : 'This machine has ' . $amount . ' of memory, and Tabularr needs at least 1 GB, so a library scan can run out of memory and fail.',
                helpTitle: 'When a Task Runs Out of Memory',
                help: [
                    'A task that runs out of memory stops, and its row on the Tasks page says that its worker process is no longer running.',
                    'A container runtime may not report it, because it reports an out-of-memory kill only for its own main process, and a worker that Linux ended inside the container shows as no kill at all.',
                ],
            ),
        ];
    }
}
