<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;

/**
 * Names a visitor from outside the local network that this server served over plain HTTP.
 *
 * Such a visitor sends its password and its session cookie unencrypted across every network
 * between it and the app. The row stays until the server restarts, because the next visit
 * may come at any time. It reads {@see PlainHttpVisitorSighting}.
 */
final readonly class PlainHttpVisitorsHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'security.plain_http_visitors';

    public function __construct(
        private PlainHttpVisitorSighting $sighting,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $address = $this->sighting->addressSeenByThisProcess();
        if ($address === null) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Visitors from outside reach Tabularr unencrypted',
                message    : sprintf(
                    '%s reached Tabularr over plain HTTP from outside the local network, so its password and session travel unencrypted. '
                    . 'Serve Tabularr through a reverse proxy with HTTPS, or reach it through a VPN such as Tailscale.',
                    $address,
                ),
                actionUrl  : '/settings/security#security-access-policy',
                actionLabel: 'Open Security Settings',
            ),
        ];
    }
}
