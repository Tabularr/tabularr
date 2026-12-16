<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Utils\PathNormalizer;

/**
 * Per-worker holder for a job's hydrated plan and its per-file entries, keyed by the file's
 * resolved on-disk path. The batch adapter seeds it once per job, after re-resolving each
 * entry's path through StaleTargetResolver, and a task's `processItem()` looks up the entry
 * for the file it is handed by `$taskRunFile->getRealPath()`.
 *
 * It is a DI singleton. The task-worker subprocess is per job, so nothing leaks between
 * jobs, and {@see initialize()} still resets prior state fully, so the object is
 * self-healing when a worker is reused.
 */
final class TaskPlanRegistry
{
    private ?object $plan = null;

    /** @var array<string, object> entry DTOs keyed by on-disk path key ({@see PathNormalizer::onDiskKey()}) */
    private array $entriesByPath = [];

    /** @var list<string> the resolved paths as seeded, in plan order */
    private array $paths = [];

    /** @var array<string, string> */
    private array $destinations = [];

    /**
     * Seed the registry for one job. Fully replaces any prior state.
     *
     * @param array<string, object> $entriesByResolvedPath entry DTO keyed by its resolved on-disk path
     */
    public function initialize(object $planDto, array $entriesByResolvedPath): void
    {
        $this->plan = $planDto;
        $this->entriesByPath = [];
        $this->paths = [];
        $this->destinations = [];
        foreach ($entriesByResolvedPath as $path => $entry) {
            $this->entriesByPath[PathNormalizer::onDiskKey((string) $path)] = $entry;
            $this->paths[] = (string) $path;
        }
    }

    /** Records the destination written for a source in this run. */
    public function recordDestination(string $source, string $destination): void
    {
        $this->destinations[PathNormalizer::onDiskKey($source)] = $destination;
    }

    /** The destination this run wrote, or the requested path before it writes anything. */
    public function destinationFor(string $source, string $requested): string
    {
        return $this->destinations[PathNormalizer::onDiskKey($source)] ?? $requested;
    }

    /** Gives a file that moved from `$from` to `$to` while the run worked the plan entry it had. */
    public function follow(string $from, string $to): void
    {
        $entry = $this->entriesByPath[PathNormalizer::onDiskKey($from)] ?? null;
        if ($entry !== null) {
            $this->entriesByPath[PathNormalizer::onDiskKey($to)] ??= $entry;
        }
    }

    /** Drop the current plan so a reused worker cannot leak entries into the next job. */
    public function clear(): void
    {
        $this->plan = null;
        $this->entriesByPath = [];
        $this->paths = [];
        $this->destinations = [];
    }

    /**
     * The resolved paths the job was seeded with, in plan order.
     *
     * @return list<string>
     */
    public function resolvedPaths(): array
    {
        return $this->paths;
    }

    /** The hydrated plan DTO for the current job, or null when none was seeded. */
    public function getPlan(): ?object
    {
        return $this->plan;
    }

    /**
     * The plan entry for a file, looked up by its resolved real path. It returns null when
     * the plan carries no entry for that path, and the task then skips the file with a
     * logged reason.
     */
    public function entryForPath(string $realPath): ?object
    {
        return $this->entriesByPath[PathNormalizer::onDiskKey($realPath)] ?? null;
    }
}
