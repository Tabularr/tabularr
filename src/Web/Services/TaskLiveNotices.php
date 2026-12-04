<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\MediaManager\PlexmatchWarnings;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;

/**
 * What a task's options say only while it is so, such as that a connected app undoes the task's
 * work, or that a schedule would keep it current. Run Task asks when it opens the options, because
 * the answer comes from the connected app or the database.
 */
final class TaskLiveNotices
{
    /** The tasks that have such notices. */
    private const array TASKS = [WritePlexmatchFiles::class, WriteNfoFiles::class];

    public function __construct(
        private readonly PlexmatchWarnings $plexmatchWarnings,
        private readonly NfoScheduleOffer $nfoSchedule,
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

    /** Whether the options offer to add the schedule that keeps written NFO files current. */
    public function offersNfoSchedule(string $taskClass): bool
    {
        return $taskClass === WriteNfoFiles::class && $this->nfoSchedule->isOffered();
    }
}
