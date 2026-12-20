<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;

/**
 * Says that Network Access is Anywhere while no password is set, so remote access is off.
 *
 * {@see NetworkAccessGuard} refuses a browser outside the local network in that state, and a
 * user who set Anywhere by hand in config.json would otherwise see the setting and wonder why
 * nothing outside connects. It is sticky, because either fix is one save.
 */
final readonly class RemoteAccessNeedsPasswordHealthCheck implements HealthCheck
{
    /** Stable id for the list row. */
    public const string KEY = 'security.remote_access_needs_password';

    public function __construct(
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if (NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()) !== NetworkAccess::Anywhere
            || $this->authPolicyFactory->current()->isEnabled()) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Remote access needs a password',
                message    : NameMark::fromStars('Devices outside the local network are refused until a password is set, although *Network Access* is *Anywhere*. ')
                    . NameMark::fromStars('Set a password, or set *Network Access* to *Local Network Only*.'),
                actionUrl  : '/settings/security',
                actionLabel: 'Open Security Settings',
            ),
        ];
    }
}
