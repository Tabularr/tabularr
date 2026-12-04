<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Hears the version each monitored connection reports, after every probe that passed.
 *
 * {@see ConnectionMonitoringDuty} calls it, and `App\Library` implements it, because
 * what a new version owes is a library refresh. The kernel binds the two.
 */
interface ServiceVersionObserver
{
    /** Best effort. A failed read or write is logged and retried on the next probe. */
    public function observe(Connection $connection, string $version): void;
}
