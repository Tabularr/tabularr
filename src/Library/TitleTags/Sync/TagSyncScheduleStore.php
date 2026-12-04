<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Models\Result;

/**
 * The schedule row a connection's own tag sync runs on.
 *
 * The row holds the interval, the pause and the next run. Settings, Schedules edits it as it
 * edits any schedule, and the connection's tag sync settings create it, rename it and set its
 * interval, as the backup schedule is edited from two pages. `App\Scheduling` implements it.
 */
interface TagSyncScheduleStore
{
    /**
     * The interval of each connection's own schedule.
     *
     * @return Result<array<int, int>> connection id to minutes
     */
    public function intervals(): Result;

    /**
     * Makes sure the connection has its schedule row, named after the connection.
     *
     * An existing row takes `$intervalMinutes` only when it differs from the row's own, so an
     * anchor time set on Settings, Schedules survives a save that left the interval alone. A new
     * row starts off when `$startsOff` is true, which a settings import asks for.
     *
     * @return Result<null>
     */
    public function keep(int $connectionId, string $connectionName, int $intervalMinutes, bool $startsOff = false): Result;

    /**
     * Deletes the connection's schedule row, if it has one.
     *
     * @return Result<null>
     */
    public function remove(int $connectionId): Result;
}
