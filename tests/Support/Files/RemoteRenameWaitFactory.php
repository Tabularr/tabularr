<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\RemoteRenameWait;
use Tests\Support\Clock\SettableMonotonicClock;

/** Builds a {@see RemoteRenameWait} that reads the real disk and never sleeps. */
final class RemoteRenameWaitFactory
{
    /**
     * Each probe spends one poll interval of a settable clock, so a rename that never lands
     * fails at the deadline in a few hundred probes rather than a minute.
     */
    public static function onDisk(): RemoteRenameWait
    {
        $clock = new SettableMonotonicClock();

        return new RemoteRenameWait($clock, static function (string $path) use ($clock): bool {
            $clock->advance(SettingsRegistry::REMOTE_RENAME_POLL_MICROSECONDS / 1_000_000);
            clearstatcache(true, $path);

            return file_exists($path);
        });
    }
}
