<?php

declare(strict_types=1);

namespace App\MediaServer\Health;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\MediaServer\ProviderSetup\ProviderPrimaryLibraries;
use App\MediaServer\ProviderSetup\ProviderPrimaryWords;
use Override;

/**
 * Warns about each media server with a library whose agent has Tabularr as its primary provider.
 *
 * Plex then matches every item of the library again under Tabularr's ids, which takes away chosen
 * posters and the IMDb, TMDB, and TheTVDB ids, and hides the watched marks of the same series in
 * another library, until the library is moved back. The check reads the verdict the last reading of
 * the server kept in {@see ProviderPrimaryLibraries}, because a check may not call a server. It cannot
 * be dismissed, and it clears once a sync or the Add to Plex dialog finds Plex Series primary again.
 */
final readonly class ProviderPrimaryHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'mediaserver.provider_primary';

    public function __construct(
        private ConnectionRegistry $connections,
        private ProviderPrimaryLibraries $libraries,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $held = $this->libraries->heldIfRead();
        if ($held === null) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check which media server libraries use Tabularr first', 'its record of the libraries that use Tabularr as their first metadata provider', 'a library uses Tabularr as its first metadata provider')];
        }
        $issues = [];
        foreach ($this->connections->getEnabledConnections() as $connection) {
            $titles = $held[$connection->id] ?? [];
            if ($titles === []) {
                continue;
            }
            $name = $connection->name !== '' ? $connection->name : $connection->id;
            $issues[] = new HealthIssue(
                key        : self::KEY . '.' . $connection->id,
                severity   : HealthSeverity::Warning,
                title      : ProviderPrimaryWords::title($name, $titles),
                message    : ProviderPrimaryWords::warning($name, $titles),
                actionUrl  : '/help/guides/connections/tabularr-metadata-provider#how-agents-work',
                actionLabel: 'Read About Agents',
                dismissable: false,
                fingerprint: implode(',', $titles),
            );
        }

        return $issues;
    }
}
