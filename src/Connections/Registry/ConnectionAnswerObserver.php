<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Hears each check of the connection monitor that a connection answered, so work owed to a
 * connection that did not answer can start when the monitor sees it answer again, with no poll of
 * its own.
 */
interface ConnectionAnswerObserver
{
    /** The monitor asked the connection and it answered. */
    public function answered(Connection $connection): void;
}
