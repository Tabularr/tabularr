<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionHealthTransition;
use App\Connections\Registry\ConnectionOutage;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class ConnectionHealthLedgerTest extends TestCase
{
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
        $this->ledger = new ConnectionHealthLedger(
            $mainDatabase,
            new SqliteRunnerFactory(),
            new SpyLogger(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItEmitsOnlyConfirmedEdgesAfterAReachableBaseline(): void
    {
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, 'fingerprint-a', '00'));
        self::assertSame(ConnectionHealthTransition::NeverAnswered, $this->observe(false, 'fingerprint-a', '01'));
        self::assertSame(ConnectionHealthTransition::FirstAnswered, $this->observe(true, 'fingerprint-a', '02'));

        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, 'fingerprint-a', '03'));
        self::assertSame(ConnectionHealthTransition::Lost, $this->observe(false, 'fingerprint-a', '04'));
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, 'fingerprint-a', '05'));
        self::assertSame(ConnectionHealthTransition::Restored, $this->observe(true, 'fingerprint-a', '06'));
        self::assertSame(ConnectionHealthTransition::None, $this->observe(true, 'fingerprint-a', '07'));

        $row = $this->db->querySingle(
            "SELECT status, consecutive_failures, last_checked_at, state_changed_at
               FROM \"runtime\".\"connection_health_states\" WHERE connection_config_key = 'radarr_main'",
            true,
        );
        self::assertIsArray($row);
        self::assertSame('available', $row['status']);
        self::assertSame(0, $row['consecutive_failures']);
        self::assertSame('2026-08-31 00:00:07.000', $row['last_checked_at']);
        self::assertSame('2026-08-31 00:00:06.000', $row['state_changed_at']);
    }

    public function testAChangedFingerprintStartsANewSilentBaseline(): void
    {
        self::assertSame(ConnectionHealthTransition::None, $this->observe(true, 'fingerprint-a', '00'));
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, 'fingerprint-b', '01'));
        self::assertSame(ConnectionHealthTransition::NeverAnswered, $this->observe(false, 'fingerprint-b', '02'));
        self::assertSame(ConnectionHealthTransition::FirstAnswered, $this->observe(true, 'fingerprint-b', '03'));
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, 'fingerprint-b', '04'));
        self::assertSame(ConnectionHealthTransition::Lost, $this->observe(false, 'fingerprint-b', '05'));
    }

    public function testPruneRemovesOnlyConnectionsOutsideTheCurrentMonitorSet(): void
    {
        self::assertSame(ConnectionHealthTransition::None, $this->observe(true, 'a', '00', 'radarr_main'));
        self::assertSame(ConnectionHealthTransition::None, $this->observe(true, 'b', '01', 'sonarr_main'));

        $prune = $this->ledger->pruneExcept(['sonarr_main']);
        self::assertTrue($prune->isSuccess());
        self::assertSame(1, $prune->getValue());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."connection_health_states"'));
        self::assertSame('sonarr_main', $this->db->querySingle('SELECT connection_config_key FROM "runtime"."connection_health_states"'));

        $pruneAll = $this->ledger->pruneExcept([]);
        self::assertTrue($pruneAll->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."connection_health_states"'));
    }

    /** An outage runs from the last probe the connection answered to the probe that saw it back. */
    public function testEachOutageIsKeptWithWhenTheConnectionAnsweredBeforeAndAfterIt(): void
    {
        $this->observe(true, 'a', '01');
        $this->observe(false, 'a', '02');
        self::assertSame([], $this->kept(), 'One failed probe is no outage.');
        $this->observe(false, 'a', '03');
        $this->observe(false, 'a', '04');
        self::assertSame(['01 to open'], $this->kept());
        $this->observe(true, 'a', '05');
        $this->observe(true, 'a', '06');
        $this->observe(false, 'a', '07');
        $this->observe(false, 'a', '08');
        self::assertSame(['01 to 05', '06 to open'], $this->kept());
    }

    /** A connection whose address or key changed, or that is asked no more, ends the outage it had. */
    public function testAnOutageEndsWhenTheSettingsChangeOrTheConnectionIsAskedNoMore(): void
    {
        $this->observe(false, 'a', '01');
        $this->observe(false, 'a', '02');
        $this->observe(false, 'b', '03');
        $this->observe(false, 'b', '04');
        self::assertSame([' to 04', ' to open'], $this->kept());

        self::assertTrue($this->ledger->pruneExcept(['sonarr_main'])->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."connection_outages" WHERE ended_at IS NULL'));
        $this->observe(false, 'c', '05');
        $this->observe(false, 'c', '06');
        self::assertTrue($this->ledger->pruneExcept([])->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM "runtime"."connection_outages" WHERE ended_at IS NULL'));
    }

    /** @return list<string> each kept outage, oldest first, as the seconds it runs from and to */
    private function kept(): array
    {
        $rows = $this->db->query(<<<'SQL'
            SELECT substr(answered_before, 18, 2) || ' to ' || COALESCE(substr(ended_at, 18, 2), 'open')
            FROM "runtime"."connection_outages" ORDER BY id
            SQL);
        self::assertNotFalse($rows);
        $kept = [];
        while ($row = $rows->fetchArray(SQLITE3_NUM)) {
            self::assertIsString($row[0]);
            $kept[] = $row[0];
        }

        return $kept;
    }

    private function observe(
        bool $reachable,
        string $fingerprint,
        string $seconds,
        string $connectionId = 'radarr_main',
    ): ConnectionHealthTransition {
        $result = $this->ledger->observe(
            $connectionId,
            $fingerprint,
            $reachable ? null : 'Radarr unreachable: HTTP 500.',
            '2026-08-31 00:00:' . $seconds . '.000',
            2,
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    public function testEveryObservationPersistsItsFailureCountAndTransitionTime(): void
    {
        $expected = [
            [false, 'unknown', 1, '00', ConnectionHealthTransition::None],
            [false, 'never_answered', 2, '00', ConnectionHealthTransition::NeverAnswered],
            [true, 'available', 0, '02', ConnectionHealthTransition::FirstAnswered],
            [false, 'available', 1, '02', ConnectionHealthTransition::None],
            [false, 'unavailable', 2, '04', ConnectionHealthTransition::Lost],
            [true, 'available', 0, '05', ConnectionHealthTransition::Restored],
        ];
        foreach ($expected as $index => [$reachable, $status, $failures, $changed, $transition]) {
            self::assertSame($transition, $this->observe($reachable, 'sequence', sprintf('%02d', $index)));
            $row = $this->db->querySingle(
                'SELECT status, consecutive_failures, state_changed_at FROM runtime.connection_health_states',
                true,
            );
            self::assertIsArray($row);
            self::assertSame([$status, $failures, '2026-08-31 00:00:' . $changed . '.000'], [
                $row['status'], $row['consecutive_failures'], $row['state_changed_at'],
            ]);
        }
        $pruned = $this->ledger->pruneExcept([]);
        self::assertTrue($pruned->isSuccess());
        self::assertSame(1, $pruned->getValue());
    }

    public function testNonpositiveFailureThresholdClampsToOne(): void
    {
        self::assertSame(ConnectionHealthTransition::None, $this->observe(true, 'threshold', '00'));
        $result = $this->ledger->observe('radarr_main', 'threshold', 'Radarr unreachable: HTTP 500.', 'later', 0);
        self::assertTrue($result->isSuccess());
        self::assertSame(ConnectionHealthTransition::Lost, $result->getValue());
    }

    /**
     * A run that found a connection down asks it again only on an answer the monitor saw after
     * that, so neither an answer from before nor a probe after it that failed reads as one.
     */
    public function testAnsweredSinceNeedsAnAnswerAfterTheTime(): void
    {
        $sonarr = self::connection('sonarr_main', 'sonarr', 'key-b');
        $fingerprint = ConnectionHealthLedger::fingerprint($sonarr);
        $this->observe(true, $fingerprint, '10', $sonarr->id);
        self::assertFalse($this->ledger->answeredSince($sonarr, '2026-08-31 00:00:20.000')->getValue(), 'An answer from before is no answer.');

        $this->observe(false, $fingerprint, '30', $sonarr->id);
        self::assertFalse($this->ledger->answeredSince($sonarr, '2026-08-31 00:00:20.000')->getValue(), 'A failed probe after is no answer, though the status is still available.');

        $this->observe(true, $fingerprint, '40', $sonarr->id);
        self::assertTrue($this->ledger->answeredSince($sonarr, '2026-08-31 00:00:20.000')->getValue());
        self::assertFalse($this->ledger->answeredSince(self::connection('sonarr_main', 'sonarr', 'key-new'), '2026-08-31 00:00:20.000')->getValue(), 'A row of an older key says nothing.');
    }

    /**
     * The monitor's unavailable connections, with the time each was lost and its latest
     * failure. A connection that is available, that was not asked about, or whose address or
     * key changed since its row was written is left out.
     */
    public function testOutagesNameOnlyConnectionsStillHeldUnavailable(): void
    {
        $radarr = self::connection('radarr_main', 'radarr', 'key-a');
        $sonarr = self::connection('sonarr_main', 'sonarr', 'key-b');
        $plex = self::connection('plex_main', 'plex', 'key-c');
        $lidarr = self::connection('lidarr_main', 'lidarr', 'key-d');
        foreach ([$radarr, $sonarr, $lidarr] as $connection) {
            $this->observe(true, ConnectionHealthLedger::fingerprint($connection), '00', $connection->id);
            $this->observe(false, ConnectionHealthLedger::fingerprint($connection), '10', $connection->id);
            $this->observe(false, ConnectionHealthLedger::fingerprint($connection), '20', $connection->id);
        }
        $this->observe(true, ConnectionHealthLedger::fingerprint($plex), '00', $plex->id);
        $this->observe(true, ConnectionHealthLedger::fingerprint($sonarr), '30', $sonarr->id);
        $rekeyed = self::connection('radarr_main', 'radarr', 'key-new');

        $read = $this->ledger->outages([$rekeyed, $sonarr, $plex, $lidarr]);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(
            ['lidarr_main' => new ConnectionOutage('2026-08-31 00:00:20.000', 'Radarr unreachable: HTTP 500.')],
            $read->getValue(),
        );
        self::assertSame([], $this->ledger->outages([])->getValue());
    }

    /**
     * A connection that has never answered is held unavailable after as many failed checks in a
     * row as hold one that answered before, so tasks stop asking it and waiting for its time
     * limit. No Lost event is written, because Tabularr never had the connection, and it is held
     * since its first failed check. Its first answer makes it available, again with no event.
     */
    public function testAConnectionThatNeverAnsweredIsHeldAfterTheSameFailedChecks(): void
    {
        $lidarr = self::connection('lidarr_main', 'lidarr', 'key-d');
        $fingerprint = ConnectionHealthLedger::fingerprint($lidarr);

        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, $fingerprint, '00', $lidarr->id));
        self::assertSame([], $this->ledger->outages([$lidarr])->getValue());
        self::assertSame(ConnectionHealthTransition::NeverAnswered, $this->observe(false, $fingerprint, '10', $lidarr->id));
        self::assertEquals(
            ['lidarr_main' => new ConnectionOutage('2026-08-31 00:00:00.000', 'Radarr unreachable: HTTP 500.')],
            $this->ledger->outages([$lidarr])->getValue(),
        );
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, $fingerprint, '20', $lidarr->id));
        self::assertSame('2026-08-31 00:00:00.000', $this->ledger->outages([$lidarr])->getValue()['lidarr_main']->since);
        self::assertSame([], $this->ledger->answering([$lidarr])->getValue());

        self::assertSame(ConnectionHealthTransition::FirstAnswered, $this->observe(true, $fingerprint, '30', $lidarr->id));
        self::assertSame([], $this->ledger->outages([$lidarr])->getValue());
        self::assertSame(['lidarr_main'], $this->ledger->answering([$lidarr])->getValue());
        self::assertSame(ConnectionHealthTransition::None, $this->observe(false, $fingerprint, '40', $lidarr->id));
        self::assertSame(ConnectionHealthTransition::Lost, $this->observe(false, $fingerprint, '50', $lidarr->id));
    }

    /** A connection the monitor has not asked, has only failed to reach, or asked under other settings is left out. */
    public function testOnlyAConnectionWithAGoodAnswerIsAnswering(): void
    {
        $good = self::connection('plex_main', 'plex', 'key-a');
        $wavering = self::connection('emby_main', 'emby', 'key-b');
        $lost = self::connection('sonarr_main', 'sonarr', 'key-c');
        $neverUp = self::connection('lidarr_main', 'lidarr', 'key-d');
        $unasked = self::connection('jellyfin_main', 'jellyfin', 'key-e');
        foreach ([[$good, [true]], [$wavering, [true, false]], [$lost, [true, false, false]], [$neverUp, [false, false]]] as [$connection, $answers]) {
            foreach ($answers as $index => $reachable) {
                $this->observe($reachable, ConnectionHealthLedger::fingerprint($connection), '0' . $index, $connection->id);
            }
        }

        $answering = fn(Connection ...$connections): mixed => $this->ledger->answering(array_values($connections))->getValue();

        self::assertEqualsCanonicalizing(['plex_main', 'emby_main'], $answering($good, $wavering, $lost, $neverUp, $unasked));
        self::assertSame([], $answering(self::connection('plex_main', 'plex', 'key-new')));
        self::assertSame([], $answering());
    }

    /** Each failed probe replaces the stored failure, and a success clears it. */
    public function testTheLatestFailureIsKeptUntilAProbeSucceeds(): void
    {
        $failures = [];
        foreach ([null, 'Sonarr unreachable: HTTP 404.', 'Sonarr no longer serves API v3.', null] as $index => $failure) {
            $result = $this->ledger->observe('sonarr_main', 'f', $failure, '2026-08-31 00:00:0' . $index . '.000', 2);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $failures[] = $this->db->querySingle('SELECT failure_message FROM runtime.connection_health_states');
        }

        self::assertSame([null, 'Sonarr unreachable: HTTP 404.', 'Sonarr no longer serves API v3.', null], $failures);
    }

    /**
     * The fingerprint is the one rows already on disk were written with, so an upgrade keeps
     * every stored state rather than starting each connection over.
     */
    public function testTheFingerprintKeepsTheStoredSpelling(): void
    {
        $connection = new Connection('a', 'A', 'RADARR', true, ' HOST ', 123, true, '/base/', 'key', '');

        self::assertSame(
            hash('sha256', "radarr\0host\0" . "123\0" . "1\0base\0key"),
            ConnectionHealthLedger::fingerprint($connection),
        );
    }

    /**
     * A task's run asks the ledger which of its connections the monitor holds, and services a page
     * builds carry the run watch that asks it, so both reads look a connection up by its config
     * key, the table's primary key, rather than reading every row.
     */
    public function testEachReadLooksAConnectionUpByItsKey(): void
    {
        $one = $this->db->querySingle("EXPLAIN QUERY PLAN SELECT fingerprint, status, consecutive_failures, state_changed_at FROM \"runtime\".\"connection_health_states\" WHERE connection_config_key = 'lab-sonarr'", true);
        $held = $this->db->querySingle("EXPLAIN QUERY PLAN SELECT connection_config_key, fingerprint, state_changed_at, failure_message FROM \"runtime\".\"connection_health_states\" WHERE status IN ('unavailable') AND connection_config_key IN ('lab-sonarr', 'lab-radarr')", true);

        self::assertIsArray($one);
        self::assertIsArray($held);
        self::assertStringContainsString('sqlite_autoindex_connection_health_states_1 (connection_config_key=?)', RowCast::string($one['detail']));
        self::assertStringContainsString('sqlite_autoindex_connection_health_states_1 (connection_config_key=?)', RowCast::string($held['detail']));
    }

    private static function connection(string $id, string $type, string $key): Connection
    {
        return new Connection($id, ucfirst($type), $type, true, 'host', 80, false, '', $key, '');
    }
}
