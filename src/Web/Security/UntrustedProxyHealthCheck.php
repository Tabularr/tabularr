<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Net\IpRange;
use App\Core\Utils\NameMark;

/**
 * Names a local peer that relays requests without being in `security_trusted_proxies`.
 *
 * {@see ClientAddress} treats every request it relays as remote, so a reverse proxy added in
 * front of the app without listing it refuses outside visitors. The row names its address so
 * the user can list it. It reads {@see UntrustedProxySighting}, which forgets a sighting at
 * restart, and it goes quiet as soon as the address is listed.
 */
final readonly class UntrustedProxyHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'security.untrusted_proxy';

    public function __construct(
        private UntrustedProxySighting $sighting,
        private AuthPolicyFactory      $authPolicyFactory,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $peer = $this->sighting->peerSeenByThisProcess();
        if ($peer === null || IpRange::matchesAny($peer, $this->authPolicyFactory->current()->trustedProxies)) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : NameMark::fromStars('A proxy is not in *Trusted Proxies*'),
                message    : sprintf(
                    'Requests from %1$s carry a forwarded client address, so they are treated as coming from outside the local network. '
                    . NameMark::fromStars('If a reverse proxy runs at %1$s, add it to *Trusted Proxies*.'),
                    $peer,
                ),
                actionUrl  : '/settings/security#network',
                actionLabel: 'Open Security Settings',
            ),
        ];
    }
}
