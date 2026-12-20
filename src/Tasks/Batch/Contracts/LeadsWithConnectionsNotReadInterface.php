<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that reads connections, such as one that asks Sonarr, Radarr, or Lidarr to rescan
 * the files it changed, and names the connections it could not read before everything else in the
 * run's closing line, as {@see \App\Connections\Registry\ConnectionsNotRead} words them. Asked after
 * the last batch. A run whose processor gives a sentence ends Completed with errors, because one of
 * the connections it reads did not answer or was left out.
 */
interface LeadsWithConnectionsNotReadInterface
{
    /** The sentence that names the connections the run could not read, or '' when it read them all. */
    public function connectionsNotReadLead(): string;

    /** Whether that sentence names only connections the connection monitor holds unavailable. */
    public function leadNamesOnlyUnavailable(): bool;
}
