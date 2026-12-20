<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\HostResources;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;

/**
 * Applies a task's `memory_limit_mb` option to the worker process that is about
 * to run it.
 *
 * The task worker is a detached `bin/task-worker.php` subprocess, spawned through
 * {@see \App\Core\Process\PhpCliCommand}, so it inherits whatever the system php.ini sets.
 * The Caddyfile's `php_ini memory_limit` governs only the FrankenPHP web SAPI and never
 * reaches here, so this is the single place that applies the declared `memory_limit_mb`
 * option. A batch task run by `bin/run.php` gets it too, from
 * {@see \App\Tasks\Cli\BatchTaskCliExecutor}. See {@see TaskRegistry}.
 *
 * A task that declares no `memory_limit_mb` of its own falls through to the engine
 * baseline, {@see SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB}, rather than
 * staying on whatever the interpreter inherited. Left inherited, every task but the scan
 * family runs at the CLI php.ini default, measured at 128M in production, while reading the
 * library in bulk. A baseline is tier 1 of the precedence chain rather than a fabricated
 * tier-3 default, which is the tier this belongs in: a task's own declared value still
 * wins, as `tasks.default_file_time_limit_seconds` sits under a task's declared file limit. See
 * CODING_STANDARDS "Task options — three tiers, one owner", and the same reasoning in
 * {@see \App\Config\CliOptions}.
 *
 * The machine's real ceiling outranks all three tiers. Whatever the chain resolves to, the
 * applied value is the smaller of that and the effective memory ceiling from
 * {@see HostResources::effectiveMemoryBytes()}, which is the cgroup's cap where there is one
 * and the host's physical RAM where there is not. A tier is a preference and a memory
 * ceiling is a fact, and no preference is announced over a fact.
 *
 * Under a 128 MiB container cap the scan family's declared 2048M was applied and announced
 * verbatim, the worker was killed at 225 rows, and `docker inspect` reported
 * `OOMKilled=false` because it was an exec'd child rather than PID 1. Every line the app
 * wrote was consistent, and none named the number that ended the run. See docs/PACKAGING.md "Give
 * it at least 1 GB".
 *
 * The clamp may go below {@see SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB}, which is
 * intended: a floor above a hard ceiling is a fiction, and the floor exists to stop an
 * install from being needlessly small rather than to argue with the kernel.
 *
 * It does not turn every container OOM into a clean PHP fatal. PHP's `memory_limit` governs
 * one process's arena, while the cgroup governs the resident total of every process in the
 * container. Under a real 128 MiB cap the limit is applied and announced as 128M, honestly,
 * and the worker is still killed, because the web tier, the task worker and mediainfo
 * together do not fit in 128 MiB whatever any one of them promises. Tabularr needs 1 GB in
 * all, as {@see \App\Core\Health\MemoryCeilingHealthCheck} says. Landing the limit on the ceiling makes an arena overrun report itself
 * through {@see TaskWorkerRunner}'s shutdown guard with both figures in it, and it cannot
 * make the kernel stop counting the other processes.
 */
final class WorkerMemoryLimit
{
    public const string OPTION_KEY = 'memory_limit_mb';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly HostResources   $hostResources,
    ) {}

    /**
     * Apply the run's memory ceiling. It returns the value applied in MB, or null when
     * nothing could be applied, because the declared value was unusable or ini_set refused.
     *
     * The before and after values are logged at info level. Raising a worker's ceiling, or
     * lowering it on a box whose CLI php.ini was more generous than this option, is the kind
     * of change that must be visible in the task log when a run later dies of memory
     * exhaustion.
     *
     * @param array<string, mixed> $options Resolved task options for this job.
     */
    public function apply(array $options): ?int
    {
        $declared = array_key_exists(self::OPTION_KEY, $options);
        $declaredMb = $declared ? Cast::toInt($options[self::OPTION_KEY]) : 0;

        if ($declared && $declaredMb < 1) {
            // Treated as if the task had declared nothing. An unusable value is not a policy,
            // so it does not get a policy's power to lower a generous inherited limit, and it
            // falls through to the baseline on the raise-only path below.
            $this->logger->warning(sprintf(
                'Ignoring unusable %s=%s; falling back to the %dM baseline.',
                self::OPTION_KEY,
                var_export($options[self::OPTION_KEY], true),
                SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB,
            ), LogCategory::forClass(self::class));
            $declared = false;
        }

        $requestedMb = $declared ? $declaredMb : SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB;
        $tierMb = max(SettingsRegistry::TASK_WORKER_MEMORY_LIMIT_MIN_MB, $requestedMb);
        $previous = (string) ini_get('memory_limit');
        $previousBytes = AppMemoryProbe::parseMemoryLimit($previous);

        // Two ceilings, because they bind different things.
        //
        //  - The sizing ceiling is the smaller of the cgroup's cap and the machine's RAM. It
        //    bounds the number the app chose, the tier value, because announcing a 2 GB
        //    ceiling on a machine that has 1 GB is false either way.
        //  - The hard ceiling is the cgroup's alone, and it is the only one allowed to lower
        //    a limit the operator chose. Physical RAM is a soft wall with swap behind it, and
        //    an operator who set a generous php.ini, or no limit at all, on bare metal keeps
        //    what they chose. A cgroup is a hard wall, and honoring it overrules nobody.
        $sizingMb = $this->sizingCeilingMb();
        $hardBytes = $this->hostResources->cgroupMemoryLimitBytes();
        $hardMb = $hardBytes === null ? null : max(1, intdiv($hardBytes, 1048576));

        $effectiveMb = $sizingMb === null ? $tierMb : min($tierMb, $sizingMb);
        $loweredByCeiling = $effectiveMb < $tierMb;

        // The baseline only raises. A declared option is a policy and applies in both
        // directions, which is how the scan family pins itself to its own ceiling, while the
        // baseline exists only to stop an unstated inherited limit from being too low, so an
        // operator who set a more generous CLI php.ini, or no limit at all, keeps what they
        // chose.
        //
        // The hard ceiling is the exception, as a lab run found: an inherited limit
        // larger than the cgroup's cap is the state that has to be corrected, and treating
        // it as already generous enough is what leaves it uncorrected.
        $inheritedAboveHardCeiling = $hardBytes !== null
            && ($previousBytes === null || $previousBytes > $hardBytes);
        $mustApply = $declared
            || ($previousBytes !== null && $previousBytes < $effectiveMb * 1048576)
            || $inheritedAboveHardCeiling;

        if (!$mustApply) {
            $this->logger->debug(sprintf(
                'Inherited memory_limit %s already meets the %dM baseline; left as is.',
                $previous === '' ? 'unset' : $previous,
                $effectiveMb,
            ), LogCategory::forClass(self::class));
            return null;
        }

        if (ini_set('memory_limit', $effectiveMb . 'M') === false) {
            $this->logger->warning(sprintf(
                'Could not set memory_limit to %dM; staying on %s.',
                $effectiveMb,
                $previous,
            ), LogCategory::forClass(self::class));
            return null;
        }

        $clamped = '';
        if ($loweredByCeiling) {
            // Named explicitly, because this is the line that answers why a 2 GB task died
            // at 128 MB for someone reading a task log afterwards.
            $clamped = sprintf(
                ' (lowered from the configured %dM to the %dM %s)',
                $requestedMb,
                $effectiveMb,
                $hardBytes === null
                    ? 'physical memory on this machine'
                    : 'memory ceiling this container runs under',
            );
        } elseif ($inheritedAboveHardCeiling) {
            $clamped = sprintf(
                ' (the inherited %s exceeded the %dM memory ceiling this container runs under)',
                $previous === '' ? 'unlimited setting' : $previous,
                $hardMb ?? 0,
            );
        } elseif ($effectiveMb !== $requestedMb) {
            $clamped = sprintf(' (raised from the configured %dM to the %dM floor)', $requestedMb, $effectiveMb);
        }

        $this->logger->verbose(sprintf(
            'Worker memory_limit %s -> %dM%s (%s).',
            $previous,
            $effectiveMb,
            $clamped,
            $declared ? 'declared by the task' : 'engine baseline',
        ), LogCategory::forClass(self::class));

        return $effectiveMb;
    }

    /**
     * The effective memory ceiling in whole MB, or null when this process is not
     * constrained by one.
     *
     * It rounds down, and never below 1. A ceiling reported as the MB it does not quite
     * reach would put PHP's limit just above the kernel's, which is the one arrangement that
     * keeps the anonymous kill this method exists to replace.
     */
    private function sizingCeilingMb(): ?int
    {
        $ceilingBytes = $this->hostResources->effectiveMemoryBytes();
        if ($ceilingBytes === null) {
            return null;
        }

        return max(1, intdiv($ceilingBytes, 1048576));
    }
}
