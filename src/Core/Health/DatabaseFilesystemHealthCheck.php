<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Config\Config;
use App\Config\Loading\DatabaseDirectoryPreflight;

/**
 * Puts a network-filesystem database directory on Settings, Status.
 *
 * In practice the row is the NFS one. A CIFS or SMB directory never reaches here, because
 * the boot preflight refuses to start and there is no running app to render a Status page.
 * {@see DatabaseDirectoryPreflight} carries the measured hang behind that. NFS boots, and
 * this row is the other half of that decision, because booting with a risk is defensible
 * only when the risk is stated somewhere the operator sees after the startup line has
 * scrolled away.
 *
 * The check is general rather than hard-coded to NFS, so a type moving between the
 * preflight's refuse and warn lists carries this row with it.
 *
 * It is cheap and non-throwing, as {@see HealthCheck} requires: one read of
 * `/proc/self/mounts` and a prefix match, with no process, socket or query.
 */
final class DatabaseFilesystemHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'database-on-network-filesystem';

    public function __construct(
        private readonly Config                     $config,
        private readonly DatabaseDirectoryPreflight $preflight,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $finding = $this->preflight->inspect($this->config->getDbDir());
        if ($finding === null) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                // A refused type is an Error rather than a Warning, because seeing one here
                // means the app booted past a check that should have stopped it.
                severity: $finding->refuses ? HealthSeverity::Error : HealthSeverity::Warning,
                title: sprintf('Databases are on a %s mount', strtoupper($finding->filesystemType)),
                message: $finding->message,
                actionUrl: '/settings/database',
                actionLabel: 'Open Database Settings',
            ),
        ];
    }
}
