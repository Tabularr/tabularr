<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * Whether a column or rule group's source is connected, so its rules apply.
 *
 * {@see MediaServerGroupVisibility} answers from the install's connections.
 */
interface SourceGroupVisibility
{
    public function isGroupVisible(string $groupKey): bool;

    /**
     * The connections a visible group's rows come from that cannot be used, by config.json key to
     * the name a person reads, such as a Sonarr whose key is blank while Radarr's is set. A file
     * whose own media manager is one of them reads none of the group's values, as
     * {@see \App\Web\Query\MediaManagerGate} describes. It is empty for a group that is not
     * visible, whose every rule matches nothing already, and for any group but a media manager's.
     *
     * @return array<string, string>
     */
    public function unusableConnections(string $groupKey): array;
}
