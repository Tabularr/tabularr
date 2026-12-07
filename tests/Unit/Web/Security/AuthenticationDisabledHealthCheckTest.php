<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\Health\HealthSeverity;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Web\Security\AuthenticationDisabledHealthCheck;
use App\Web\Security\AuthPolicyFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;

/**
 * The standing alert while the app has no sign-in, and the seven days a dismissal holds.
 */
final class AuthenticationDisabledHealthCheckTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDismissalExpiresAtExactlySevenDays(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/Security/security_clock.php';

        $now = \Tests\Support\Web\Security\SecurityClock::$now;
        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, 'fake cursor', DbClock::fromTimestamp($now - 7 * 86400));

        self::assertSame('local-network|returned-after:' . DbClock::fromTimestamp($now - 7 * 86400), $this->check('none')->issues()[0]->fingerprint);

        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, 'fake cursor', DbClock::fromTimestamp($now - 7 * 86400 + 1));
        self::assertSame('fake cursor', $this->check('none')->issues()[0]->fingerprint);
    }

    private InMemoryNoticeRepository $dismissals;

    protected function setUp(): void
    {
        $this->dismissals = new InMemoryNoticeRepository();
    }

    public function testItRaisesTheAlertWhileAuthenticationIsOff(): void
    {
        $issues = $this->check('none')->issues();

        self::assertCount(1, $issues);
        self::assertSame(AuthenticationDisabledHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Reminder, $issues[0]->severity, 'No password is a choice a person may keep, so it is a reminder.');
        self::assertSame('No password is set', $issues[0]->title);
        self::assertSame(
            'No password is set, so any device on the local network can use Tabularr. This is a reminder rather than a problem. '
            . 'Set a password on the Security page of Settings, or dismiss the reminder if you trust everyone who can reach Tabularr. '
            . 'A dismissed reminder comes back after seven days, or at once when more devices can use Tabularr.',
            $issues[0]->message,
        );
        self::assertSame('/settings/security', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->hasAction());
        self::assertTrue($issues[0]->dismissable);
        self::assertNotSame('', $issues[0]->fingerprint);
    }

    /** The cursor holds still between reads, so the health notifications announce the row once. */
    public function testTheCursorHoldsStillUntilTheNextDismissal(): void
    {
        $first = $this->check('none')->issues()[0]->fingerprint;
        self::assertSame($first, $this->check('none')->issues()[0]->fingerprint);

        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, $first, '2026-01-02 03:04:05');
        self::assertSame('local-network|returned-after:2026-01-02 03:04:05', $this->check('none')->issues()[0]->fingerprint);
        self::assertSame('local-network|returned-after:2026-01-02 03:04:05', $this->check('none')->issues()[0]->fingerprint);
    }

    /** A dismissal stored its own time as the cursor, and once it expires the row still returns. */
    public function testAnExpiredDismissalWhoseCursorIsItsTimeStillReturns(): void
    {
        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, '2026-09-22 11:42:27', '2026-09-22 11:42:27');

        self::assertNotSame('2026-09-22 11:42:27', $this->check('none')->issues()[0]->fingerprint);
    }

    /** An allowed network is served without a password too, so the row names it. */
    public function testItNamesTheAllowedNetworksWhenThereAreAny(): void
    {
        self::assertSame(
            'No password is set, so any device on the local network or an allowed network can use Tabularr.',
            strstr($this->check('none', '100.64.0.0/10')->issues()[0]->message, ' This is', true),
        );
    }

    /** A Desktop Server on loopback serves one computer, so the row names that computer alone. */
    public function testADesktopServerOnThisComputerOnlyNamesThisComputer(): void
    {
        putenv('APP_MACOS_DESKTOP=1');

        try {
            self::assertSame(
                'No password is set, so anyone who uses this computer can use Tabularr.',
                strstr($this->check('none', listen: 'this_computer')->issues()[0]->message, ' This is', true),
            );
            self::assertSame(
                'No password is set, so any device on the local network can use Tabularr.',
                strstr($this->check('none', listen: 'network')->issues()[0]->message, ' This is', true),
            );
        } finally {
            putenv('APP_MACOS_DESKTOP');
        }
    }

    /**
     * A dismissal holds for the reach it was read at. A person who dismissed the reminder while a
     * Desktop Server served this computer alone sees it again when the server opens to the local
     * network, or when an allowed network is added, because more devices can use Tabularr without
     * a password than the dismissed reminder named.
     */
    public function testADismissalComesBackWhenMoreDevicesCanUseTabularr(): void
    {
        putenv('APP_MACOS_DESKTOP=1');

        try {
            $dismissed = $this->check('none', listen: 'this_computer')->issues()[0]->fingerprint;
            $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, $dismissed, DbClock::fromTimestamp(time() - 60));
            self::assertSame($dismissed, $this->check('none', listen: 'this_computer')->issues()[0]->fingerprint, 'The same reach stays dismissed.');

            $network = $this->check('none', listen: 'network')->issues()[0]->fingerprint;
            self::assertNotSame($dismissed, $network, 'The local network can now use Tabularr, which the dismissed reminder did not name.');
            self::assertSame($network, $this->check('none', listen: 'network')->issues()[0]->fingerprint, 'The returned reminder holds still, so it is announced once.');

            $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, $network, DbClock::fromTimestamp(time() - 60));
            self::assertSame($network, $this->check('none', listen: 'network')->issues()[0]->fingerprint);
            self::assertNotSame($network, $this->check('none', '100.64.0.0/10', 'network')->issues()[0]->fingerprint, 'An allowed network reaches more devices too.');
        } finally {
            putenv('APP_MACOS_DESKTOP');
        }
    }

    /** A reach that shrinks names fewer devices than the person dismissed, so it stays dismissed. */
    public function testADismissalHoldsWhenFewerDevicesCanUseTabularr(): void
    {
        $dismissed = $this->check('none', '100.64.0.0/10')->issues()[0]->fingerprint;
        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, $dismissed, DbClock::fromTimestamp(time() - 60));

        self::assertSame($dismissed, $this->check('none')->issues()[0]->fingerprint);
    }

    /** @return array<string, array{string}> */
    public static function enabledMethods(): array
    {
        return [
            'forms' => ['forms'],
            'basic' => ['basic'],
        ];
    }

    #[DataProvider('enabledMethods')]
    public function testItSaysNothingWhileAuthenticationIsOn(string $method): void
    {
        self::assertSame([], $this->check($method)->issues());
    }

    /**
     * A fresh dismissal hides the row, which is the aggregator's rule: it hides a
     * dismissable issue whose fingerprint equals the ledger's. The check reports the stored
     * one back while the dismissal is inside its window.
     */
    public function testAFreshDismissalIsEchoedBackSoTheRowStaysHidden(): void
    {
        $this->dismissals->seed(
            NoticeKind::Health,
            AuthenticationDisabledHealthCheck::KEY,
            'dismissed-at-this-cursor',
            DbClock::fromTimestamp(time() - 86400),
        );

        self::assertSame('dismissed-at-this-cursor', $this->check('none')->issues()[0]->fingerprint);
    }

    /** One second under seven days is still inside the window. */
    public function testTheWindowHoldsRightUpToSevenDays(): void
    {
        $this->dismissals->seed(
            NoticeKind::Health,
            AuthenticationDisabledHealthCheck::KEY,
            'still-quiet',
            DbClock::fromTimestamp(time() - (7 * 86400) + 60),
        );

        self::assertSame('still-quiet', $this->check('none')->issues()[0]->fingerprint);
    }

    /** Past seven days the cursor moves, which is what brings the row back. */
    public function testTheAlertReturnsOnceTheDismissalIsSevenDaysOld(): void
    {
        $this->dismissals->seed(
            NoticeKind::Health,
            AuthenticationDisabledHealthCheck::KEY,
            'stale',
            DbClock::fromTimestamp(time() - (7 * 86400) - 60),
        );

        self::assertNotSame('stale', $this->check('none')->issues()[0]->fingerprint);
    }

    /** An unreadable stamp reads as expired, because a hidden alert is the worse answer. */
    public function testAnUnreadableStampBringsTheAlertBack(): void
    {
        $this->dismissals->seed(NoticeKind::Health, AuthenticationDisabledHealthCheck::KEY, 'stale', 'not a date');

        self::assertNotSame('stale', $this->check('none')->issues()[0]->fingerprint);
    }

    /** A dismissal of some other key says nothing about this one. */
    public function testAnotherKeysDismissalDoesNotHideThisAlert(): void
    {
        $this->dismissals->seed(NoticeKind::Health, 'tasks.failed', 'someone-elses-cursor');

        self::assertNotSame('someone-elses-cursor', $this->check('none')->issues()[0]->fingerprint);
    }

    /** @phpstan-impure */
    private function check(string $method, string $allowedNetworks = '', string $listen = ''): AuthenticationDisabledHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAllowedNetworks')->willReturn($allowedNetworks);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);
        $config->method('fileSettingString')->willReturn($listen);

        return new AuthenticationDisabledHealthCheck(
            new AuthPolicyFactory($config),
            $config,
            $this->dismissals,
            self::createStub(ResultHandler::class),
        );
    }
}
