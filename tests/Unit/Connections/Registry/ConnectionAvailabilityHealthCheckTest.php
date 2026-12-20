<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionAvailabilityHealthCheck;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;

/**
 * The Settings → Status row for connections the monitor holds unavailable, read from a real
 * ledger on an in-memory runtime schema, with dates in UTC.
 */
final class ConnectionAvailabilityHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private SqliteConnection $db;
    private ConnectionHealthLedger $ledger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->db->exec('CREATE TABLE "runtime"."connection_health_states" (
            connection_config_key TEXT PRIMARY KEY,
            fingerprint TEXT NOT NULL,
            status TEXT NOT NULL,
            consecutive_failures INTEGER NOT NULL DEFAULT 0,
            last_checked_at TEXT NOT NULL,
            state_changed_at TEXT,
            failure_message TEXT
        )');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->ledger = new ConnectionHealthLedger($mainDatabase, new SqliteRunnerFactory(), new SpyLogger());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testSilentWhileEveryConnectionAnswers(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $this->observe($sonarr, true, '2026-10-11 14:00:00');

        self::assertSame([], $this->check([$sonarr])->issues());
    }

    public function testNamesOneLostConnectionAndSinceWhen(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $this->lose($sonarr, '2026-10-11 14:32:05');

        self::assertEquals([
            new HealthIssue(
                key: ConnectionAvailabilityHealthCheck::KEY,
                severity: HealthSeverity::Warning,
                title: 'Lab Sonarr is unavailable',
                message: UnbrokenTimes::in('The connection "Lab Sonarr" has been unavailable since 2026-10-11 14:32:05. Sonarr ')
                    . 'unreachable: HTTP 404. Syncs and updates that need it fail until the connection is '
                    . 'available again, and this clears when it is.',
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            ),
        ], $this->check([$sonarr])->issues());
    }

    /** A subtitle manager that does not answer costs New Subtitles its provider and score, which the row says. */
    public function testALostSubtitleManagerSaysWhatNewSubtitlesGoesWithout(): void
    {
        $bazarr = self::connection('bazarr_main', 'Lab Bazarr', 'bazarr');
        $this->lose($bazarr, '2026-10-11 14:32:05');

        self::assertSame(
            UnbrokenTimes::in('The connection "Lab Bazarr" has been unavailable since 2026-10-11 14:32:05. Sonarr unreachable: HTTP 404. ')
            . NameMark::fromStars('*New Subtitles* gets no provider or score for a subtitle Bazarr downloads, and *Delete and Blacklist* and ')
            . NameMark::fromStars('*Ask* Bazarr to Sync fail, until Bazarr answers again, and this clears when it does.'),
            $this->check([$bazarr])->issues()[0]->message,
        );
    }

    public function testALostSubtitleManagerBesideAnotherConnectionSaysWhatEachCosts(): void
    {
        $connections = [self::connection('sonarr_main', 'Lab Sonarr', 'sonarr'), self::connection('bazarr_main', 'Lab Bazarr', 'bazarr')];
        foreach ($connections as $connection) {
            $this->lose($connection, '2026-10-11 14:30:00');
        }

        self::assertStringEndsWith(
            NameMark::fromStars('Syncs and updates that need "Lab Sonarr" fail until it is available again. *New Subtitles* gets no provider ')
            . NameMark::fromStars('or score for a subtitle Bazarr downloads, and *Delete and Blacklist* and *Ask* Bazarr to Sync fail, until ')
            . 'Bazarr answers again. This clears when every connection answers.',
            $this->check($connections)->issues()[0]->message,
        );
    }

    public function testNamesEveryLostConnectionInOneRow(): void
    {
        $connections = [
            self::connection('sonarr_main', 'Lab Sonarr', 'sonarr'),
            self::connection('plex_main', 'Lab Plex', 'plex'),
            self::connection('emby_main', '', 'emby'),
        ];
        foreach ($connections as $index => $connection) {
            $this->lose($connection, '2026-10-11 14:3' . $index . ':00');
        }

        $issues = $this->check($connections)->issues();

        self::assertCount(1, $issues);
        self::assertSame('3 connections are unavailable', $issues[0]->title);
        self::assertSame(
            UnbrokenTimes::in('The connections "Lab Sonarr" since 2026-10-11 14:30:00, "Lab Plex" since 2026-10-11 14:31:00, and ')
            . UnbrokenTimes::in('"emby_main" since 2026-10-11 14:32:00 have been unavailable. The check of "Lab Sonarr" says: ')
            . 'Sonarr unreachable: HTTP 404. The check of "Lab Plex" says: Sonarr unreachable: HTTP 404. The '
            . 'check of "emby_main" says: Sonarr unreachable: HTTP 404. Syncs and updates that need them fail '
            . 'until the connection is available again, and this clears when it is.',
            $issues[0]->message,
        );
    }

    /** A Sonarr that dropped API v3 is named with the version it serves, which is what to act on. */
    public function testARetiredApiVersionIsTheReasonGiven(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $reason = 'Sonarr no longer serves API v3, the version Tabularr uses. It serves v6, so keep Sonarr '
            . 'on a release that still serves v3 until Tabularr supports v6.';
        $this->observe($sonarr, true, '2026-10-11 13:00:00');
        $this->observe($sonarr, false, '2026-10-11 13:05:00', $reason);
        $this->observe($sonarr, false, '2026-10-11 13:10:00', $reason);

        $issues = $this->check([$sonarr])->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString(UnbrokenTimes::in('since 2026-10-11 13:10:00. ') . $reason . ' Syncs', $issues[0]->message);
    }

    /**
     * A connection the monitor saw answer again, one switched off, and one whose key changed
     * since it was lost are not reported, because the stored state no longer describes them.
     */
    public function testClearsWhenTheConnectionAnswersIsDisabledOrChanges(): void
    {
        $back = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $this->lose($back, '2026-10-11 14:30:00');
        $this->observe($back, true, '2026-10-11 14:45:00');
        $disabled = self::connection('radarr_main', 'Lab Radarr', 'radarr');
        $this->lose($disabled, '2026-10-11 14:30:00');
        $rekeyed = self::connection('plex_main', 'Lab Plex', 'plex');
        $this->lose($rekeyed, '2026-10-11 14:30:00');

        $check = $this->check([
            $back,
            new Connection('radarr_main', 'Lab Radarr', 'radarr', false, 'host', 80, false, '', 'key', ''),
            new Connection('plex_main', 'Lab Plex', 'plex', true, 'host', 80, false, '', 'new-key', ''),
        ]);

        self::assertSame([], $check->issues());
    }

    /**
     * Claims audit 2026-12-12, finding 6: a lost connection is a row, and once the ledger cannot
     * be read the check must still say something, because Settings, Status reads an empty list
     * from every check as "No problems detected."
     */
    public function testALedgerThatCannotBeReadIsNotReportedAsNoProblem(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $this->lose($sonarr, '2026-10-11 14:32:05');
        self::assertCount(1, $this->check([$sonarr])->issues(), 'The control: a lost connection is a row.');

        $this->db->exec('DROP TABLE "runtime"."connection_health_states"');

        self::assertNotSame([], $this->check([$sonarr])->issues(), 'The check could not read whether any connection is lost, so Status must not say No problems detected.');
        self::assertNotChecked($this->check([$sonarr])->issues(), ConnectionAvailabilityHealthCheck::KEY);
    }

    /** With no connection set up there is nothing to check, so nothing is read and nothing is said. */
    public function testNoConnectionReadsNothing(): void
    {
        $this->db->exec('DROP TABLE "runtime"."connection_health_states"');

        self::assertSame([], $this->check([])->issues());
    }

    /** @param list<Connection> $connections */
    private function check(array $connections): ConnectionAvailabilityHealthCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn(array_values(array_filter(
            $connections,
            static fn(Connection $connection): bool => $connection->enabled,
        )));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : SettingsRegistry::defaultFor($key),
        );

        return new ConnectionAvailabilityHealthCheck(
            $registry,
            $this->ledger,
            new DateFormatterFactory($config, new AutomaticSettings()),
            new ResultHandler(new SpyLogger()),
        );
    }

    private function lose(Connection $connection, string $at): void
    {
        $this->observe($connection, true, '2026-10-11 13:00:00');
        $this->observe($connection, false, '2026-10-11 13:05:00');
        $this->observe($connection, false, $at);
    }

    private function observe(Connection $connection, bool $reachable, string $at, string $failure = 'Sonarr unreachable: HTTP 404.'): void
    {
        $result = $this->ledger->observe($connection->id, ConnectionHealthLedger::fingerprint($connection), $reachable ? null : $failure, $at, 2);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private static function connection(string $id, string $name, string $type): Connection
    {
        return new Connection($id, $name, $type, true, 'host', 80, false, '', 'key', '');
    }
}
