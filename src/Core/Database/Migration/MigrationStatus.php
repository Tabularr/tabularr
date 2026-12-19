<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * What the schema migration is doing right now, as seen from outside the process doing it.
 */
enum MigrationStatus: string
{
    /** Nothing to do, or the last run finished cleanly, so the app serves normally. */
    case Idle = 'idle';

    /** A migration is in progress. The app serves the progress gate and nothing else. */
    case Running = 'running';

    /**
     * A step failed and the database is part-migrated.
     *
     * It is the one state where refusing to serve is kinder than serving, because every query
     * now runs against a schema the code does not expect, so an app that appears to work is
     * handing the user wrong answers and 500s until someone reads a log.
     */
    case Failed = 'failed';

    /**
     * The database is older than the oldest schema this release migrates, so nothing ran.
     *
     * The app holds every request and reads no table of that database, because its code
     * expects columns the old schema lacks.
     */
    case TooOld = 'too_old';

    /**
     * The database comes from a newer release, so nothing ran.
     *
     * The app holds every request and reads no table of that database, because it cannot know
     * what the newer schema changed.
     */
    case TooNew = 'too_new';

    /**
     * The backup an update makes before its first step could not be made, so nothing ran.
     *
     * The database is as the earlier version left it, and the app holds every request and reads
     * no table of it, because its code expects the new schema. The update tries again after a
     * hold, as after a failed step.
     */
    case NotBackedUp = 'not_backed_up';

    /**
     * The update failed {@see \App\Config\SettingsRegistry::MIGRATION_TRIES} times at the same
     * step, so nothing starts it again until a person chooses Try Again or goes back to the version
     * they had. A step that keeps failing would otherwise be started again for good, every try
     * ending where the last one did, while the page went on saying the update was running.
     */
    case Stopped = 'stopped';

    /** Whether normal traffic must be held back while the app is in this state. */
    public function blocksRequests(): bool
    {
        return $this !== self::Idle;
    }

    /** Whether only a person ends this state, by a restart, a restore or a new database. */
    public function needsAction(): bool
    {
        return $this === self::Failed || $this === self::TooOld || $this === self::TooNew || $this === self::NotBackedUp || $this === self::Stopped;
    }

    /** Whether the update is held for a while and then tried again, after a failed step or a backup that was not made. */
    public function retriesAfterHold(): bool
    {
        return $this === self::Failed || $this === self::NotBackedUp;
    }
}
