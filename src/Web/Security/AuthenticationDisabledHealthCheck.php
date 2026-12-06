<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;

/**
 * Says so, on every page, while the app has no sign-in.
 *
 * The shipped default is no authentication, which [docs/SECURITY.md](../../../docs/SECURITY.md)
 * explains and keeps: a self-hoster's first boot is on their own machine, and a login they
 * did not ask for is a wall in front of an app they are trying to evaluate. The network gate
 * keeps such an install to its local network and its allowed networks, and this row says
 * that every device there can use the app. A Desktop Server set to This Computer Only serves
 * that computer alone, and the row says so.
 *
 * It is a reminder rather than a problem, because no password is a choice a person may keep, and
 * a new install has made no mistake by keeping the default. It is dismissable, because a user who
 * has decided their network is trusted should not be nagged, and it comes back after seven days,
 * because that decision is worth re-reading. The seven days are measured from the dismissal
 * rather than from a fixed calendar window: the check reports the stored fingerprint back while
 * the dismissal is fresh, which is what {@see \App\Core\Health\SystemHealthService} compares,
 * and reports a new one once it is not. A dismissal also holds only for the devices the reminder
 * named when it was dismissed, so it comes back at once when more of them can use Tabularr, as when
 * a Desktop Server that served this computer alone opens to the local network.
 */
final readonly class AuthenticationDisabledHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI and the dismiss POST can target it. */
    public const string KEY = 'security.authentication_off';

    /** How long a dismissal holds before the alert comes back. */
    public const int QUIET_DAYS = 7;

    private const int SECONDS_PER_DAY = 86400;

    /** The cursor while the alert has never been dismissed. */
    private const string NEVER_DISMISSED = 'never-dismissed';

    /** Prefixes an expired dismissal's time, so the cursor never equals a stored timestamp. */
    private const string RETURNED_AFTER = 'returned-after:';

    /** Prefixes a dismissal's time when more devices can use Tabularr than it named. */
    private const string WIDER_AFTER = 'wider-after:';

    /** Ends the reach that opens a fingerprint, which a fingerprint from before the reach has not. */
    private const string REACH_END = '|';

    /** The reach of a Desktop Server that serves this computer alone. */
    private const string REACH_THIS_COMPUTER = 'this-computer';

    /** The reach of the local network, and the prefix of the local network with allowed networks. */
    private const string REACH_LOCAL_NETWORK = 'local-network';

    public function __construct(
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
        private NoticeRepository  $notices,
        private ResultHandler     $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if ($this->authPolicyFactory->current()->isEnabled()) {
            return [];
        }

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Reminder,
                title      : 'No password is set',
                message    : 'No password is set, so ' . $this->whoCanUseIt() . ' This is a reminder rather than a problem. '
                    . 'Set a password on the Security page of Settings, or dismiss the reminder if you trust everyone who can reach Tabularr. '
                    . 'A dismissed reminder comes back after seven days, or at once when more devices can use Tabularr.',
                actionUrl  : '/settings/security',
                actionLabel: 'Open Security Settings',
                dismissable: true,
                fingerprint: $this->fingerprint(),
            ),
        ];
    }

    /** Who reaches the app without signing in. A Desktop Server on loopback serves one computer. */
    private function whoCanUseIt(): string
    {
        return match (true) {
            $this->reach() === self::REACH_THIS_COMPUTER => 'anyone who uses this computer can use Tabularr.',
            $this->reach() === self::REACH_LOCAL_NETWORK => 'any device on the local network can use Tabularr.',
            default => 'any device on the local network or an allowed network can use Tabularr.',
        };
    }

    /**
     * The devices that can use Tabularr without a password, as a word the fingerprint opens with:
     * this computer, the local network, or the local network with the allowed networks, which
     * carry a digest of their list, because another list can reach other devices.
     */
    private function reach(): string
    {
        if (DesktopServer::runsHere()
            && ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING)) === ListenScope::ThisComputer) {
            return self::REACH_THIS_COMPUTER;
        }
        $networks = preg_split('/[\s,]+/', strtolower(trim($this->config->getSecurityAllowedNetworks())), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($networks === []) {
            return self::REACH_LOCAL_NETWORK;
        }
        sort($networks);

        return self::REACH_LOCAL_NETWORK . '+' . substr(sha1(implode(',', array_unique($networks))), 0, 12);
    }

    /**
     * Whether a dismissal read at the reach `$dismissed` still covers the devices of `$now`: the
     * same reach, or a smaller one, such as the local network after an allowed network was taken
     * away. A dismissal from before the fingerprint named a reach covers every reach, so an update
     * does not bring back a reminder a person dismissed days ago.
     */
    private static function covers(?string $dismissed, string $now): bool
    {
        return $dismissed === null
            || $dismissed === $now
            || $now === self::REACH_THIS_COMPUTER
            || ($now === self::REACH_LOCAL_NETWORK && str_starts_with($dismissed, self::REACH_LOCAL_NETWORK));
    }

    /**
     * The occurrence cursor: the stored one while a dismissal is still inside its quiet
     * window, and a value that stays the same until the next dismissal otherwise.
     *
     * Echoing the stored value is what hides the row, because the aggregator hides a
     * dismissable issue whose fingerprint equals the ledger's. An expired dismissal reports
     * its own time behind a prefix, which no stored cursor equals, so the row returns. A cursor
     * that holds still between reads lets the health notifications announce the row once.
     */
    private function fingerprint(): string
    {
        $reach = $this->reach() . self::REACH_END;
        $storedResult = $this->notices->all(NoticeKind::Health)->log($this->resultHandler, __METHOD__);
        if ($storedResult->isFailure()) {
            return $reach . self::NEVER_DISMISSED;
        }

        $dismissal = $storedResult->getValue()[self::KEY] ?? null;
        if ($dismissal === null || $dismissal->dismissedAt === null) {
            return $reach . self::NEVER_DISMISSED;
        }

        $dismissedAt = DbClock::parse($dismissal->dismissedAt);
        $now = time();
        if ($dismissedAt === null || ($now - $dismissedAt) >= (self::QUIET_DAYS * self::SECONDS_PER_DAY)) {
            return $reach . self::RETURNED_AFTER . $dismissal->dismissedAt;
        }
        $end = strpos($dismissal->fingerprint, self::REACH_END);

        return self::covers($end === false ? null : substr($dismissal->fingerprint, 0, $end), $this->reach())
            ? $dismissal->fingerprint
            : $reach . self::WIDER_AFTER . $dismissal->dismissedAt;
    }
}
