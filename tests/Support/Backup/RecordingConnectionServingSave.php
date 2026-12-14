<?php

declare(strict_types=1);

namespace Tests\Support\Backup;

use App\Backup\ConnectionServingSave;
use App\Library\Libraries\ServedConnection;

/**
 * A {@see ConnectionServingSave} that writes `before` and `after` into a shared event list, so
 * a test can place the bracket around the saves it records in the same list.
 *
 * `beforeSave()` answers a fixed snapshot, and `afterSave()` keeps what it was handed, so a
 * test can see the snapshot taken before the save reach the call after it. `queueConnectionUseRuns()`
 * writes `waiting runs`.
 */
final class RecordingConnectionServingSave implements ConnectionServingSave
{
    /** @var list<list<ServedConnection>|null> */
    public array $handedAfter = [];

    /** @param list<string> $events */
    public function __construct(public array &$events) {}

    /**
     * The snapshot each beforeSave() answers.
     *
     * @return list<ServedConnection>
     */
    public static function snapshot(): array
    {
        return [new ServedConnection('plex', 7, 'plex', ['key:movies' => 1], true)];
    }

    /** @return list<ServedConnection> */
    public function beforeSave(): array
    {
        $this->events[] = 'before';

        return self::snapshot();
    }

    public function afterSave(?array $before): array
    {
        $this->events[] = 'after';
        $this->handedAfter[] = $before;

        return [];
    }

    public function queueConnectionUseRuns(): void
    {
        $this->events[] = 'waiting runs';
    }
}
