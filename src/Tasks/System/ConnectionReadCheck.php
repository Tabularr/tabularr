<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Names the running scan or sync that reads a connection, which Clear Data refuses beside.
 *
 * A scan reads a media manager or media server when a folder of it overlaps a library path that
 * names the connection, and it reads every metadata provider. A sync, and a task that changes media
 * servers, count as a scan here. A disabled connection is read by none.
 */
class ConnectionReadCheck
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly LibraryRepository $libraries,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The label of a running task that reads the connection, or null when none does. A failed read names any scan. */
    public function runningTask(Connection $connection): ?string
    {
        if (!$connection->enabled) {
            return null;
        }
        $active = $this->jobs->listActiveJobs()->log($this->resultHandler, __METHOD__);
        if ($active->isFailure()) {
            return 'A scan';
        }
        $served = null;
        foreach ($active->getValue() as $job) {
            if (JobLifecycle::tryFrom($job->status)?->isActive() !== true || !$this->readsConnections($job->taskKey)) {
                continue;
            }
            $served ??= $this->servedPaths($connection);
            if (self::overlaps($this->foldersOf($job), $served)) {
                return $this->taskRegistry->get($job->taskKey)?->getLabel() ?? 'A scan';
            }
        }

        return null;
    }

    /**
     * Whether the task asks connections about titles, rather than only writing or sweeping stored rows.
     * A task that changes media servers asks each server it changes, which may be of several types.
     */
    private function readsConnections(string $taskKey): bool
    {
        $task = $this->taskRegistry->get($taskKey);

        return $task !== null && ($task->getScanPreset() !== null
            || $task->getMediaServerType() !== null
            || $task->getMediaServerChange() !== null
            || in_array($task->getClassName(), [FinishMediaServerReadsSystemTask::class, RecentChangesSyncSystemTask::class], true));
    }

    /** @return list<string>|null the library paths that name the connection, or null for every path */
    private function servedPaths(Connection $connection): ?array
    {
        $role = ConnectionRole::forType($connection->type);
        if ($role !== ConnectionRole::MediaManager && $role !== ConnectionRole::MediaServer) {
            return null;
        }
        $libraries = $this->libraries->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return null;
        }
        $paths = [];
        foreach ($libraries->getValue() as $library) {
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                if (!is_array($path)) {
                    continue;
                }
                $servers = array_map(Cast::toString(...), (array) ($path['media_servers'] ?? []));
                if (Cast::toString($path['connection_config_key'] ?? '') === $connection->id || in_array($connection->id, $servers, true)) {
                    $paths[] = Cast::toString($path['path'] ?? '');
                }
            }
        }

        return $paths;
    }

    /** @return list<string>|null the folders the job covers, or null for every library */
    private function foldersOf(TaskJob $job): ?array
    {
        if ($job->targetPaths !== []) {
            return $job->targetPaths;
        }
        $libraryIds = TaskDefinition::libraryIds($job->options['library_ids'] ?? null);
        if ($libraryIds === []) {
            return null;
        }
        $paths = $this->libraries->listActivePaths($libraryIds)->log($this->resultHandler, __METHOD__);

        return $paths->isFailure() ? null : array_values($paths->getValue());
    }

    /**
     * @param list<string>|null $folders
     * @param list<string>|null $served
     */
    private static function overlaps(?array $folders, ?array $served): bool
    {
        if ($folders === null || $served === null) {
            return $served !== [];
        }
        foreach ($folders as $folder) {
            foreach ($served as $path) {
                if (PathNormalizer::pathsOverlap($path, $folder)) {
                    return true;
                }
            }
        }

        return false;
    }
}
