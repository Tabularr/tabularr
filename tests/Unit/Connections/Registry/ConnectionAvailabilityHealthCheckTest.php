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
            failure_message TEXT,
            last_answered_at TEXT
        )');
        foreach (\App\Core\Database\Schema\RuntimeSchema::connectionOutageStatements() as $sql) {
            $this->db->exec($sql);
        }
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

    /**
     * One connection: the title names it, the message is one sentence of when it became
     * unavailable, and what fails until it is available is the row's help, because what its check said
     * stays on the Connections page that the row's button opens.
     */
    public function testNamesOneLostConnectionAndSinceWhen(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $this->lose($sonarr, '2026-10-11 14:32:05');

        self::assertEquals([
            new HealthIssue(
                key: ConnectionAvailabilityHealthCheck::KEY,
                severity: HealthSeverity::Warning,
                title: 'Lab Sonarr is unavailable',
                message: UnbrokenTimes::in('Lab Sonarr has been unavailable since 2026-10-11 14:32:05.'),
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
                helpTitle: 'What Fails Until It Is Available',
                help: [
                    'Syncs and updates that need Lab Sonarr fail until it is available again.',
                    'This item clears when Lab Sonarr is available again.',
                ],
            ),
        ], array_map(self::withoutParts(...), $this->check([$sonarr])->issues()));
    }

    /** Each connection has a part of its own, with the time its outage began, and an alert can name one alone. */
    public function testAnAlertCanNameOneOfTheConnectionsAlone(): void
    {
        $connections = [self::connection('lidarr_main', 'Lidarr', 'lidarr'), self::connection('bazarr_main', 'Bazarr', 'bazarr')];
        $this->lose($connections[0], '2026-12-19 14:55:00');
        $this->lose($connections[1], '2026-12-19 14:57:16');

        $parts = $this->check($connections)->issues()[0]->parts;

        self::assertNotNull($parts);
        self::assertSame(['lidarr_main' => '2026-12-19 14:55:00', 'bazarr_main' => '2026-12-19 14:57:16'], $parts->occurrences);
        $one = $parts->issueNaming(['bazarr_main']);
        self::assertSame(ConnectionAvailabilityHealthCheck::KEY, $one->key);
        self::assertSame('Bazarr is unavailable', $one->title);
        self::assertSame(UnbrokenTimes::in('Bazarr has been unavailable since 2026-12-19 14:57:16.'), $one->message);
        self::assertSame('What Fails Until It Is Available', $one->helpTitle);
    }

    /** A subtitle manager that does not answer costs New Subtitles its provider and score, which the help says. */
    public function testALostSubtitleManagerSaysWhatNewSubtitlesGoesWithout(): void
    {
        $bazarr = self::connection('bazarr_main', 'Lab Bazarr', 'bazarr');
        $this->lose($bazarr, '2026-10-11 14:32:05');

        $issue = $this->check([$bazarr])->issues()[0];

        self::assertSame('Lab Bazarr is unavailable', $issue->title);
        self::assertSame(UnbrokenTimes::in('Lab Bazarr has been unavailable since 2026-10-11 14:32:05.'), $issue->message);
        self::assertSame([
            NameMark::fromStars('*New Subtitles* gets no provider or score for a subtitle Bazarr downloads, and *Delete and Blacklist* and ')
            . NameMark::fromStars('*Ask* Bazarr to Sync fail, until Bazarr is available again.'),
            'This item clears when Lab Bazarr is available again.',
        ], $issue->help);
    }

    /** Two connections, a subtitle manager among them: both names in the title, both times in one sentence. */
    public function testALostSubtitleManagerBesideAnotherConnectionSaysWhatEachCosts(): void
    {
        $connections = [self::connection('lidarr_main', 'Lidarr', 'lidarr'), self::connection('bazarr_main', 'Bazarr', 'bazarr')];
        $this->lose($connections[0], '2026-12-19 14:55:00');
        $this->lose($connections[1], '2026-12-19 14:57:16');

        $issue = $this->check($connections)->issues()[0];

        self::assertSame('Lidarr and Bazarr are unavailable', $issue->title);
        self::assertSame(UnbrokenTimes::in('Lidarr has been unavailable since 2026-12-19 14:55:00, and Bazarr since 2026-12-19 14:57:16.'), $issue->message);
        self::assertSame('What Fails Until They Are Available', $issue->helpTitle);
        self::assertSame([
            'Syncs and updates that need Lidarr fail until it is available again.',
            NameMark::fromStars('*New Subtitles* gets no provider or score for a subtitle Bazarr downloads, and *Delete and Blacklist* and ')
            . NameMark::fromStars('*Ask* Bazarr to Sync fail, until Bazarr is available again.'),
            'This item clears when every connection is available again.',
        ], $issue->help);
    }

    /** Three connections: each named, in the title and in the one sentence of when each became unavailable. */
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
        self::assertSame('Lab Sonarr, Lab Plex, and emby_main are unavailable', $issues[0]->title);
        self::assertSame(
            UnbrokenTimes::in('Lab Sonarr has been unavailable since 2026-10-11 14:30:00, Lab Plex since 2026-10-11 14:31:00, and ')
            . UnbrokenTimes::in('emby_main since 2026-10-11 14:32:00.'),
            $issues[0]->message,
        );
        self::assertSame([
            'Syncs and updates that need Lab Sonarr, Lab Plex, and emby_main fail until they are available again.',
            'This item clears when every connection is available again.',
        ], $issues[0]->help);
    }

    /**
     * Many connections: the title names the first three and counts the rest, as a sentence of
     * Tabularr does past three names, and the message still says when each one became unavailable.
     */
    public function testManyLostConnectionsAreCountedPastThreeNames(): void
    {
        $connections = [];
        foreach (['Sonarr', 'Radarr', 'Lidarr', 'Plex', 'Jellyfin'] as $index => $name) {
            $connection = self::connection(strtolower($name) . '_main', $name, strtolower($name));
            $this->lose($connection, '2026-10-11 14:3' . $index . ':00');
            $connections[] = $connection;
        }

        $issue = $this->check($connections)->issues()[0];

        self::assertSame('Sonarr, Radarr, Lidarr, and 2 more are unavailable', $issue->title);
        self::assertSame(
            UnbrokenTimes::in('Sonarr has been unavailable since 2026-10-11 14:30:00, Radarr since 2026-10-11 14:31:00, Lidarr since ')
            . UnbrokenTimes::in('2026-10-11 14:32:00, Plex since 2026-10-11 14:33:00, and Jellyfin since 2026-10-11 14:34:00.'),
            $issue->message,
        );
    }

    /**
     * A Sonarr that dropped API v3 keeps the version it serves on the Connections page, which
     * the row's button opens, so the row says only since when it is unavailable.
     */
    public function testARetiredApiVersionStaysOnTheConnectionsPage(): void
    {
        $sonarr = self::connection('sonarr_main', 'Lab Sonarr', 'sonarr');
        $reason = 'Sonarr no longer serves API v3, the version Tabularr uses. It serves v6, so keep Sonarr '
            . 'on a release that still serves v3 until Tabularr supports v6.';
        $this->observe($sonarr, true, '2026-10-11 13:00:00');
        $this->observe($sonarr, false, '2026-10-11 13:05:00', $reason);
        $this->observe($sonarr, false, '2026-10-11 13:10:00', $reason);

        $issues = $this->check([$sonarr])->issues();

        self::assertCount(1, $issues);
        self::assertSame(UnbrokenTimes::in('Lab Sonarr has been unavailable since 2026-10-11 13:10:00.'), $issues[0]->message);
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

    /** The issue as Health shows it, without the parts an alert reads. */
    private static function withoutParts(HealthIssue $issue): HealthIssue
    {
        return new HealthIssue($issue->key, $issue->severity, $issue->title, $issue->message, $issue->actionUrl, $issue->actionLabel, $issue->dismissable, $issue->fingerprint, $issue->commands, $issue->button, $issue->helpTitle, $issue->help);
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
