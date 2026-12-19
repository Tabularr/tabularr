<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Utils\NameMark;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;

/**
 * Says that a relay on this computer passes its visitors in as if they sat at it.
 *
 * It reads {@see LoopbackRelaySighting}. The row is dismissable per host, because a name only
 * the user gave this computer, such as an alias in the hosts file, looks the same as a relay. Its
 * title says what the relay costs, so the message names only the address it saw and the fix.
 */
final readonly class LoopbackRelayHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'security.loopback_relay';

    public function __construct(
        private LoopbackRelaySighting $sighting,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $host = $this->sighting->hostSeenByThisProcess();
        if ($host === null) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'A relay on this computer lets visitors in as local',
                message    : sprintf(
                    'A visit from this computer itself asked for %s, which is not the address and port a browser here uses to reach Tabularr. '
                    . 'A relay such as socat, ssh -R, or a port forward does this. Remove it, or put a reverse proxy that sends '
                    . NameMark::fromStars('X-Forwarded-For in its place and list it in *Trusted Proxies*.'),
                    $host,
                ),
                actionUrl  : '/settings/security#security-access-policy',
                actionLabel: 'Open Security Settings',
                dismissable: true,
                fingerprint: $host,
            ),
        ];
    }
}
