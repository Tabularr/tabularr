<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\HostResources;
use App\Core\Utils\ByteFormatter;

/**
 * Names a container memory limit before a job dies of it, when this machine's real memory
 * ceiling is below the smallest ceiling the task engine accepts for a run.
 *
 * It is a row rather than a log line because the platform misreports the failure. Under a
 * 128 MiB cap the worker was killed and `docker inspect` reported `OOMKilled=false`, because
 * the cgroup killed a child process rather than PID 1 and Docker fills that field only from
 * the init process's own OOM event. A user in that state has a failed job, a healthy
 * container, and a container runtime denying that an OOM happened, with nothing pointing at
 * the memory limit they set in their NAS's app UI. See docs/PACKAGING.md "Give it at least 256 MB".
 *
 * The threshold is {@see SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB}, and it is
 * measured. On the lab's 1,830-file subset, a first full index under a real container cap
 * fails at 128 MiB, where the worker is OOM-killed, and completes at 256 MiB, 512 MiB and
 * 1 GiB. 256 is also what that constant means, the smallest ceiling the engine will run a
 * task under, so the row fires where a run has been measured to die and stays silent where
 * it has been measured to work.
 *
 * The scan family's declared 2048M is not the threshold. It is a ceiling rather than a
 * requirement, since the measured steady-state working set is about 70 MiB, so warning
 * against it would put a red row on every correctly-sized 1 GiB container.
 *
 * It is cheap and non-throwing, as {@see HealthCheck} requires: two small `/proc` and `/sys`
 * reads, with no process, socket or query.
 */
final class MemoryCeilingHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'memory-ceiling-undercuts-tasks';

    public function __construct(
        private readonly HostResources $hostResources,
        private readonly ByteFormatter $byteFormatter,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $ceilingBytes = $this->hostResources->effectiveMemoryBytes();
        if ($ceilingBytes === null) {
            return [];
        }

        $wantedBytes = SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB * 1048576;
        if ($ceilingBytes >= $wantedBytes) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: 'Less memory available than tasks need',
                message: $this->message($ceilingBytes, $wantedBytes),
            ),
        ];
    }

    /**
     * The sentence a reader can act on: what the ceiling is, where it comes from, what the
     * app does about it, and what a failure looks like when the ceiling is too low.
     *
     * The two sources are worded differently. A container limit names a field in a NAS app
     * UI that the reader can change, and a machine's total memory names something they
     * cannot, so telling them to raise it would be advice they cannot take.
     */
    private function message(int $ceilingBytes, int $wantedBytes): string
    {
        $ceiling = $this->byteFormatter->format($ceilingBytes);
        $wanted = $this->byteFormatter->format($wantedBytes);

        $source = $this->hostResources->cgroupMemoryLimitBytes() !== null
            ? sprintf(
                'Tabularr\'s container or service is limited to %s of memory, below the %s the task engine '
                . 'needs to run anything. Raise the memory limit where it is set. %s is '
                . 'enough for Tabularr, and a first library index has been measured to fail below '
                . 'it.',
                $ceiling,
                $wanted,
                $wanted,
            )
            : sprintf(
                'This machine has %s of memory, below the %s the task engine needs to run anything. '
                . 'A first library index has been measured to fail below that.',
                $ceiling,
                $wanted,
            );

        return $source
            . ' When it does fail, expect no explanation from the platform: a container runtime'
            . ' reports an out-of-memory kill only for its own main process, so a worker killed'
            . ' inside the container is shown as no kill at all.';
    }
}
