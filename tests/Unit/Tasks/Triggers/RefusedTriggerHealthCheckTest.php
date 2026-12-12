<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Health\HealthIssue;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Triggers\RefusedTriggerHealthCheck;
use App\Tasks\Triggers\TriggerCaller;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRefusalCause;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;

/**
 * The warning about a trigger whose calls are refused: which refused calls raise it, what it
 * says, and what clears it. Each call goes through the real repository at a time the test sets.
 */
final class RefusedTriggerHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    use AssertsResults;

    private const int HOUR = 3600;
    private const string REASON = 'The API token is invalid, revoked, or expired.';

    private SqliteConnection $db;
    private TriggerReceiptRepository $receipts;
    private RefusedTriggerHealthCheck $check;
    private int $now;

    protected function setUp(): void
    {
        $this->now = DbClock::parse('2026-11-20 09:14:00') ?? 0;
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE triggers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, source TEXT NOT NULL, is_enabled INTEGER NOT NULL)');
        $this->db->exec("INSERT INTO triggers VALUES (1, 'Sonarr imports', 'sonarr', 1), (2, 'Bazarr cleanup', 'bazarr', 1), (3, 'Nightly script', 'script', 1)");
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->receipts = new TriggerReceiptRepository($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), fn(): int => $this->now);
        $this->check = $this->checkOver($this->receipts);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function checkOver(TriggerReceiptRepository $receipts): RefusedTriggerHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'general.date_format' ? DateFormatter::FORMAT_ISO : 'UTC');

        return new RefusedTriggerHealthCheck($receipts, new DateFormatterFactory($config, new AutomaticSettings()), new ResultHandler(new SpyLogger()));
    }

    private static function near(): TriggerCaller
    {
        return new TriggerCaller('192.168.1.20', true);
    }

    private function refuse(int $triggerId, TriggerCaller $caller, TriggerRefusalCause $cause = TriggerRefusalCause::BadToken): void
    {
        self::assertSucceeded($this->receipts->recordRefusal($triggerId, self::REASON, $cause, $caller));
    }

    /** Three refused calls an hour apart, which is the least that warns. */
    private function refuseThrice(int $triggerId, TriggerCaller $caller, TriggerRefusalCause $cause = TriggerRefusalCause::BadToken): void
    {
        for ($call = 0; $call < 3; $call++) {
            $this->refuse($triggerId, $caller, $cause);
            $this->now += self::HOUR;
        }
    }

    /** @phpstan-impure */
    private function issue(): HealthIssue
    {
        $issues = $this->check->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    /** A Sonarr on the local network with a wrong token warns at its third call. */
    public function testTheThirdRefusedCallOfANearCallerWarns(): void
    {
        $this->refuse(1, self::near());
        $this->now += 5 * self::HOUR;
        $this->refuse(1, self::near());
        self::assertSame([], $this->check->issues());

        $this->now += 9 * self::HOUR;
        $this->refuse(1, self::near());

        $issue = $this->issue();
        self::assertSame('triggers.refused', $issue->key);
        self::assertSame('Calls to the trigger Sonarr imports are refused', $issue->title);
        self::assertSame(
            'Sonarr imports has refused its calls since 2026-11-20 09:14:00, because their API token is unknown, revoked, or expired.'
            . " Edit the trigger, create an API token on its access step, and put the new token into Sonarr's webhook.",
            $issue->message,
        );
        self::assertSame('/settings/triggers?edit_trigger=1', $issue->actionUrl);
        self::assertSame('Edit Trigger', $issue->actionLabel);
        self::assertTrue($issue->dismissable);
        self::assertSame('2026-11-20 23:14:00', $issue->fingerprint);
    }

    /** A season pack's hundred calls in an hour, or a person trying a token, are one refused call. */
    public function testABurstIsOneRefusedCall(): void
    {
        for ($call = 0; $call < 100; $call++) {
            $this->refuse(1, self::near());
            $this->now += 35;
        }

        self::assertSame(1, $this->db->querySingle('SELECT counted FROM runtime.trigger_refusals'));
        self::assertSame([], $this->check->issues());
    }

    /** A probe from an address no trigger accepted a call from never counts, however long it goes on. */
    public function testAStrangerNeverRaisesTheWarning(): void
    {
        foreach (TriggerRefusalCause::cases() as $cause) {
            if ($cause->holdsToken()) {
                continue;
            }
            for ($probe = 0; $probe < 60; $probe++) {
                $this->refuse(1, new TriggerCaller('203.0.113.' . $probe), $cause);
                $this->refuse(1, new TriggerCaller(), $cause);
                $this->now += 2 * self::HOUR;
            }
        }

        self::assertSame([], $this->check->issues());
        self::assertSame('1:0::', $this->db->querySingle("SELECT COUNT(*) || ':' || counted || ':' || ifnull(cause, '') || ':' || ifnull(warned_at, '') FROM runtime.trigger_refusals"));
    }

    /** A stranger changes neither the time nor the reason of a warning the app's own calls raised. */
    public function testAStrangerChangesNothingInAStandingWarning(): void
    {
        $this->refuseThrice(1, self::near());
        $before = $this->issue();

        $this->refuseThrice(1, new TriggerCaller('203.0.113.9'), TriggerRefusalCause::NoToken);

        self::assertEquals($before, $this->issue());
    }

    /** A Sonarr outside the network counts once any trigger accepted a call from its address. */
    public function testAnAddressATriggerAcceptedBeforeCounts(): void
    {
        $remote = new TriggerCaller('203.0.113.9');
        self::assertSucceeded($this->receipts->recordAccepted(2, $remote));
        $this->refuseThrice(1, $remote);

        self::assertSame('Calls to the trigger Sonarr imports are refused', $this->issue()->title);
    }

    /** The address of a near caller is not kept, because near callers count anyway. */
    public function testANearCallersAddressIsNotKept(): void
    {
        self::assertSucceeded($this->receipts->recordAccepted(1, self::near()));
        self::assertSucceeded($this->receipts->recordAccepted(1, new TriggerCaller()));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.trigger_refusals'));
    }

    /** A request that holds one of this installation's tokens is no stranger's, wherever it came from. */
    public function testACallHoldingAnotherTokenCountsAndKeepsTheNewestRefusal(): void
    {
        $this->refuse(1, new TriggerCaller('203.0.113.9'));
        for ($call = 0; $call < 3; $call++) {
            $this->now += self::HOUR;
            self::assertSucceeded($this->receipts->countRefusal(1, TriggerRefusalCause::OtherToken));
        }

        self::assertStringContainsString("because they carry a token other than the trigger's own.", $this->issue()->message);
        self::assertSame(self::REASON, $this->db->querySingle('SELECT reason FROM runtime.trigger_refusals'));
        self::assertSame('2026-11-20 09:14:00', $this->db->querySingle('SELECT refused_at FROM runtime.trigger_refusals'));
    }

    /** @return iterable<string, array{TriggerRefusalCause, int, non-empty-string}> */
    public static function causes(): iterable
    {
        $token = " Edit the trigger, create an API token on its access step, and put the new token into Sonarr's webhook.";
        yield 'no token' => [TriggerRefusalCause::NoToken, 1, 'because they carry no API token.' . $token];
        yield 'a token in the URL' => [TriggerRefusalCause::UrlToken, 1, 'because they carry their API token in the URL, where it is never read.' . $token];
        yield 'a token without the permission' => [TriggerRefusalCause::MissingScope, 1, 'because their API token may not fire triggers.' . $token];
        yield 'the wrong method' => [TriggerRefusalCause::WrongMethod, 1, "because they use the wrong HTTP method. Set Sonarr's webhook to call it with POST."];
        yield 'the wrong method for Bazarr' => [TriggerRefusalCause::WrongMethod, 2, "because they use the wrong HTTP method. Set Bazarr's webhook to call it with GET."];
        yield 'a script with no token' => [TriggerRefusalCause::NoToken, 3, 'because they carry no API token. Edit the trigger, create an API token on its access step, and put the new token into the calling app or script.'];
    }

    /** @param non-empty-string $ending */
    #[DataProvider('causes')]
    public function testEachCauseIsSaidWithItsFix(TriggerRefusalCause $cause, int $triggerId, string $ending): void
    {
        $this->refuseThrice($triggerId, self::near(), $cause);

        self::assertStringEndsWith($ending, $this->issue()->message);
    }

    public function testSeveralTriggersAreOneRow(): void
    {
        $this->refuseThrice(1, self::near());
        $this->refuseThrice(2, self::near(), TriggerRefusalCause::NoToken);

        $issue = $this->issue();

        self::assertSame('Calls to 2 triggers are refused', $issue->title);
        self::assertSame(
            'Bazarr cleanup has refused its calls since 2026-11-20 12:14:00, because they carry no API token.'
            . ' Sonarr imports has refused its calls since 2026-11-20 09:14:00, because their API token is unknown, revoked, or expired.'
            . " Edit each of them, create an API token on its access step, and put the new token into its app's webhook.",
            $issue->message,
        );
        self::assertSame('/settings/triggers', $issue->actionUrl);
        self::assertSame('Open Triggers', $issue->actionLabel);
    }

    /** The next accepted call clears the warning, and it takes three new refused calls to come back. */
    public function testAnAcceptedCallClearsIt(): void
    {
        $this->refuseThrice(1, self::near());
        self::assertSucceeded($this->receipts->recordAccepted(1, self::near()));
        self::assertSame([], $this->check->issues());

        $this->refuse(1, self::near());
        self::assertSame([], $this->check->issues());
        $this->now += self::HOUR;
        $this->refuseThrice(1, self::near());
        self::assertStringContainsString('since 2026-11-20 12:14:00,', $this->issue()->message);
    }

    /** An accepted call from outside the network clears it too, and its address is the one kept. */
    public function testAnAcceptedCallFromOutsideClearsIt(): void
    {
        self::assertSucceeded($this->receipts->recordAccepted(1, new TriggerCaller('203.0.113.9')));
        $this->refuseThrice(1, new TriggerCaller('203.0.113.9'));
        self::assertCount(1, $this->check->issues());

        self::assertSucceeded($this->receipts->recordAccepted(1, new TriggerCaller('203.0.113.10')));

        self::assertSame([], $this->check->issues());
        self::assertSame('203.0.113.10', $this->db->querySingle('SELECT accepted_address FROM runtime.trigger_refusals'));
    }

    public function testADisabledOrDeletedTriggerRaisesNothing(): void
    {
        $this->refuseThrice(1, self::near());
        $this->refuseThrice(2, self::near());
        $this->db->exec('UPDATE triggers SET is_enabled = 0 WHERE id = 1');
        $this->db->exec('DELETE FROM triggers WHERE id = 2');

        self::assertSame([], $this->check->issues());
    }

    /** The fingerprint a dismissal stores holds while a warned trigger stays refused or another recovers. */
    public function testTheFingerprintChangesOnlyWhenAnotherTriggerIsRefused(): void
    {
        $this->refuseThrice(1, self::near());
        $this->refuseThrice(2, self::near());
        $dismissed = $this->issue()->fingerprint;

        $this->refuseThrice(1, self::near());
        self::assertSame($dismissed, $this->issue()->fingerprint);
        self::assertSucceeded($this->receipts->recordAccepted(2, self::near()));
        self::assertSame($dismissed, $this->issue()->fingerprint);

        $this->refuseThrice(3, self::near());
        self::assertNotSame($dismissed, $this->issue()->fingerprint);
    }

    /** A clock that ran ahead and was set back, as on a board with no clock of its own, stops no count. */
    public function testAClockThatRanAheadStopsNoCount(): void
    {
        $this->now += 400 * 24 * self::HOUR;
        $this->refuse(1, self::near());
        $this->now -= 400 * 24 * self::HOUR;

        $this->refuse(1, self::near());
        $this->now += self::HOUR;
        $this->refuse(1, self::near());

        self::assertSame('Calls to the trigger Sonarr imports are refused', $this->issue()->title);
        self::assertStringContainsString(' since 2026-11-20 09:14:00,', $this->issue()->message);
    }

    /** A clock set back by less than the interval counts no burst twice. */
    public function testAClockSetBackALittleCountsNoBurstTwice(): void
    {
        for ($call = 0; $call < 40; $call++) {
            $this->refuse(1, self::near());
            $this->now += $call % 2 === 0 ? 30 : -60;
        }

        self::assertSame(1, $this->db->querySingle('SELECT counted FROM runtime.trigger_refusals'));
    }

    /** A trigger refused while the clock is behind an earlier warning is a new occurrence. */
    public function testAWarningAfterTheClockWasSetBackHasANewFingerprint(): void
    {
        $this->now += 400 * 24 * self::HOUR;
        $this->refuseThrice(1, self::near());
        $dismissed = $this->issue()->fingerprint;
        $this->now -= 400 * 24 * self::HOUR;

        $this->refuseThrice(2, self::near());

        self::assertGreaterThan($dismissed, $this->issue()->fingerprint);
    }

    /** Deleting one refused trigger is no new occurrence of the other, so a dismissal holds. */
    public function testDeletingATriggerKeepsTheFingerprintOfTheOthers(): void
    {
        $this->refuseThrice(1, self::near());
        $this->refuseThrice(2, self::near());
        $dismissed = $this->issue()->fingerprint;

        self::assertSucceeded($this->receipts->deleteForTrigger(2));
        $this->db->exec('DELETE FROM triggers WHERE id = 2');

        self::assertSame($dismissed, $this->issue()->fingerprint);
    }

    /** A call accepted while its trigger was being deleted leaves no row and no address. */
    public function testACallToADeletedTriggerKeepsNoAddress(): void
    {
        self::assertSucceeded($this->receipts->recordAccepted(99, new TriggerCaller('203.0.113.9')));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.trigger_refusals'));
    }

    /** A trigger refused again after it recovered is a new occurrence. */
    public function testATriggerThatRecoversAndIsRefusedAgainHasANewFingerprint(): void
    {
        $this->refuseThrice(1, self::near());
        $dismissed = $this->issue()->fingerprint;
        self::assertSucceeded($this->receipts->recordAccepted(1, self::near()));
        $this->refuseThrice(1, self::near());

        self::assertNotSame($dismissed, $this->issue()->fingerprint);
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAReadThatFailsSaysTheTriggersWereNotChecked(): void
    {
        $receipts = self::createStub(TriggerReceiptRepository::class);
        $receipts->method('refusedTriggers')->willReturn(Result::databaseFailure('locked'));

        self::assertNotChecked($this->checkOver($receipts)->issues(), RefusedTriggerHealthCheck::KEY);
    }
}
