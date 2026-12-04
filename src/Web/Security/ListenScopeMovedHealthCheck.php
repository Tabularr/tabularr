<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\Deployment\ListenScopeNotice;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\DesktopServer;
use Override;

/**
 * Tells the user once that an upgrade moved this Desktop install to this computer alone.
 *
 * It shows while the move is recorded and Reachable From is still This Computer Only. The
 * item is dismissable, and its fingerprint is the time of the move, so a later move shows
 * again. {@see ListenScopeNotice} has the other two places the move is told.
 */
final readonly class ListenScopeMovedHealthCheck implements HealthCheck
{
    public const string KEY = 'security.listen_moved';

    public function __construct(
        private Config $config,
        private ListenScopeNotice $notice,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        if (!DesktopServer::runsHere()) {
            return [];
        }
        $movedAt = $this->notice->movedAt();
        if ($movedAt === ''
            || ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING)) !== ListenScope::ThisComputer) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Other devices no longer reach Tabularr',
                message    : 'The update made Tabularr answer this computer only, because a device on your network '
                    . 'could use it without signing in. To use it from another device again, set a password, set '
                    . 'Authentication Required to Enabled, then set Reachable From to Any Device on the Network and '
                    . 'restart Tabularr.',
                actionUrl  : '/settings/security#security-access-policy',
                actionLabel: 'Open security settings',
                dismissable: true,
                fingerprint: $movedAt,
            ),
        ];
    }
}
