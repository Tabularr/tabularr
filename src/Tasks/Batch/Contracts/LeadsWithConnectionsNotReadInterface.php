<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Connections\Registry\OnlyConnectionOutages;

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

    /**
     * The config keys of the connections that sentence names, so the run names each of them once.
     *
     * @return list<string>
     */
    public function connectionsNotReadKeys(): array;

    /**
     * The problem that sentence names when it is only connections the run could not read, as
     * {@see \App\Connections\Registry\ConnectionReach::onlyOutages()} answers it, else null.
     */
    public function leadOnlyOutages(): ?OnlyConnectionOutages;
}
