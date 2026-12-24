<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\PlexmatchWarnings;
use App\Tasks\User\Manage\LockTitlesToReleases;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;

/**
 * What a task's options say only while it is so, such as that a connected app undoes the task's
 * work, that a connection does not allow it, or that a schedule would keep it current. Run Task asks
 * when it opens the options, because the answer comes from the connected app or the database.
 */
final class TaskLiveNotices
{
    /** The tasks that have such notices. */
    private const array TASKS = [WritePlexmatchFiles::class, WriteNfoFiles::class, LockTitlesToReleases::class];

    public function __construct(
        private readonly PlexmatchWarnings $plexmatchWarnings,
        private readonly NfoScheduleOffer $nfoSchedule,
        private readonly ConnectionRegistry $connections,
    ) {}

    public static function has(string $taskClass): bool
    {
        return in_array($taskClass, self::TASKS, true);
    }

    /** @return list<string> */
    public function of(string $taskClass): array
    {
        return $taskClass === WritePlexmatchFiles::class ? $this->plexmatchWarnings->all() : [];
    }

    /**
     * The connections in use that keep the task from its work because Allow Adding Release Profiles
     * is off in them. A dry run needs no permission, so the task can still be started.
     *
     * @return list<Connection>
     */
    public function withoutReleaseProfiles(string $taskClass): array
    {
        if ($taskClass !== LockTitlesToReleases::class) {
            return [];
        }

        return array_values(array_filter(
            $this->connections->getEnabledConnections(),
            static fn(Connection $connection): bool => $connection->isUsable()
                && in_array(ConnectionChange::ReleaseProfiles, ConnectionTypeCatalog::changesOf($connection->type), true)
                && !$connection->allows(ConnectionChange::ReleaseProfiles),
        ));
    }

    /** Whether the options offer to add the schedule that keeps written NFO files current. */
    public function offersNfoSchedule(string $taskClass): bool
    {
        return $taskClass === WriteNfoFiles::class && $this->nfoSchedule->isOffered();
    }
}
