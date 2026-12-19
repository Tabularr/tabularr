<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Utils\NameMark;
use App\Config\Config;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\ContainerRuntime;

/**
 * Says that this install cannot tell its visitors apart, so Local Network Only refuses no one.
 *
 * {@see RelayedVisitors} names the install. With no password the row is sticky. Under Docker
 * Desktop with a password, a dismissable row stays while Network Access is Local Network Only,
 * because anyone who reaches the port still gets the sign-in page.
 */
final readonly class RelayedVisitorsHealthCheck implements HealthCheck
{
    /** Stable id for the row shown while no password is set. */
    public const string KEY = 'security.relayed_visitors';

    /** Stable id for the Docker Desktop row shown under Local Network Only with a password set. */
    public const string LOCAL_ONLY_KEY = 'security.relayed_visitors_local_only';

    /** The one occurrence of the Local Network Only row, so a dismissal holds while it lasts. */
    private const string LOCAL_ONLY_OCCURRENCE = 'docker-desktop-local-only';

    public function __construct(
        private RelayedVisitors   $relayedVisitors,
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $relay = $this->relayedVisitors->relayName();
        if ($relay === '') {
            return [];
        }

        $isDockerDesktop = ContainerRuntime::current() === ContainerRuntime::DockerDesktop;
        if (!$this->authPolicyFactory->current()->isEnabled()) {
            return [
                new HealthIssue(
                    key        : self::KEY,
                    severity   : HealthSeverity::Warning,
                    title      : 'Anyone who reaches Tabularr can use it',
                    message    : $relay . NameMark::fromStars(' gives every visitor the same address, so Tabularr cannot tell them apart and *Local Network Only* refuses none of them. ')
                        . ($isDockerDesktop
                            ? 'Publish the port on 127.0.0.1 so only this computer reaches Tabularr, or set a password, which is what protects it here.'
                            : 'Set a password, which is what protects Tabularr here.'),
                    actionUrl  : '/settings/security',
                    actionLabel: 'Open Security Settings',
                ),
            ];
        }

        $isLocalOnly = NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()) === NetworkAccess::LocalOnly;
        if (!$isDockerDesktop || !$isLocalOnly) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::LOCAL_ONLY_KEY,
                severity   : HealthSeverity::Warning,
                title      : NameMark::fromStars('*Local Network Only* refuses no visitor here'),
                message    : NameMark::fromStars('Docker Desktop gives every visitor the same address, so *Local Network Only* refuses none of them, and anyone who reaches the port gets the sign-in page. ')
                    . 'The password protects Tabularr. To keep other computers away, publish the port on 127.0.0.1, and never forward it from your router.',
                actionUrl  : '/settings/security#security-access-policy',
                actionLabel: 'Open Security Settings',
                dismissable: true,
                fingerprint: self::LOCAL_ONLY_OCCURRENCE,
            ),
        ];
    }
}
