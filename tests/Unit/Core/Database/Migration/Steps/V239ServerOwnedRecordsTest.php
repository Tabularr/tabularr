<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V239ServerOwnedRecords;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V239 keeps the locks and the order changes of each server apart, and names the server of each order change. */
final class V239ServerOwnedRecordsTest extends LibraryMutationDatabaseTest
{
    public function testOrderChangesTakeTheServerTheirConnectionLastNamedAndLocksKeepTheirs(): void
    {
        $this->exec('DROP TABLE mediaserver_order_changes');
        $this->exec('DROP TABLE mediaserver_field_locks');
        $this->exec("CREATE TABLE mediaserver_order_changes (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL, guid TEXT NOT NULL, title TEXT NOT NULL,
            order_before TEXT NOT NULL, order_before_name TEXT NOT NULL, order_after TEXT NOT NULL, order_after_name TEXT NOT NULL, outcome TEXT NOT NULL DEFAULT '',
            outcome_kind TEXT NOT NULL DEFAULT '' CHECK (outcome_kind IN ('', 'good', 'warning')), changed_at TEXT NOT NULL, UNIQUE (connection_id, guid),
            FOREIGN KEY (connection_id) REFERENCES connections(id))");
        $this->exec("CREATE TABLE mediaserver_field_locks (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL, server_id TEXT NOT NULL, show_remote_id TEXT NOT NULL,
            remote_id TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('episode', 'season', 'show')), field TEXT NOT NULL CHECK (field IN ('title', 'summary')), text_hash TEXT NOT NULL,
            job_id INTEGER, locked_at TEXT NOT NULL, UNIQUE (connection_id, remote_id, field), FOREIGN KEY (connection_id) REFERENCES connections(id),
            FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL)");
        $this->exec("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES
            (1, 'moved', 'Moved', 'plex', '{\"plex.machine_identifier\":\"new\",\"mediaserver.changed_from\":\"first\"}'),
            (2, 'plain', 'Plain', 'plex', '{\"plex.machine_identifier\":\"only\"}'),
            (3, 'unknown', 'Unknown', 'plex', '{}'),
            (4, 'broken', 'Broken', 'plex', 'not json'),
            (5, 'jelly', 'Jelly', 'jellyfin', '{\"mediaserver.server_id\":\"jf\"}')");
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->exec("INSERT INTO mediaserver_order_changes (id, connection_id, guid, title, order_before, order_before_name, order_after, order_after_name, outcome, outcome_kind, changed_at)
                VALUES ({$id}, {$id}, 'plex://show/a', 'A', '', 'Library', 'tvdbDvd', 'DVD', 'kept', 'good', 'w{$id}')");
        }
        $this->exec("INSERT INTO mediaserver_field_locks (id, connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at)
            VALUES (9, 1, 'first', '10', '11', 'episode', 'title', 'h', NULL, 'l')");
        $step = new V239ServerOwnedRecords();

        self::assertSame([239, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
            self::assertSame(
                [[1, 'first'], [2, 'only'], [3, ''], [4, ''], [5, 'jf']],
                array_map(static fn(array $row): array => [$row['id'], $row['server_id']], $this->rows('SELECT id, server_id FROM mediaserver_order_changes ORDER BY id')),
            );
            self::assertSame(
                [['id' => 1, 'connection_id' => 1, 'server_id' => 'first', 'guid' => 'plex://show/a', 'title' => 'A', 'order_before' => '', 'order_before_name' => 'Library', 'order_after' => 'tvdbDvd', 'order_after_name' => 'DVD', 'outcome' => 'kept', 'outcome_kind' => 'good', 'changed_at' => 'w1']],
                $this->rows('SELECT * FROM mediaserver_order_changes WHERE id = 1'),
            );
            self::assertSame(
                [['id' => 9, 'connection_id' => 1, 'server_id' => 'first', 'show_remote_id' => '10', 'remote_id' => '11', 'kind' => 'episode', 'field' => 'title', 'text_hash' => 'h', 'job_id' => null, 'locked_at' => 'l']],
                $this->rows('SELECT * FROM mediaserver_field_locks'),
            );
            self::assertSame(
                ['idx_mediaserver_field_locks_job', 'idx_mediaserver_field_locks_show'],
                array_column($this->rows("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediaserver_field_locks' AND name LIKE 'idx_%' ORDER BY name"), 'name'),
            );
        }

        // Another server's item of the same number, and another server's change of the same show, are rows of their own.
        $this->exec("INSERT INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, locked_at) VALUES (1, 'new', '10', '11', 'episode', 'title', 'g', 'l')");
        $this->exec("INSERT INTO mediaserver_order_changes (connection_id, server_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
            VALUES (1, 'new', 'plex://show/a', 'A', '', 'Library', 'tvdbAiring', 'Aired', 'w')");
        self::assertSame([2, 2], [
            count($this->rows('SELECT id FROM mediaserver_field_locks WHERE connection_id = 1 AND remote_id = \'11\'')),
            count($this->rows("SELECT id FROM mediaserver_order_changes WHERE connection_id = 1 AND guid = 'plex://show/a'")),
        ]);
        self::assertSame([], $this->rows("SELECT name FROM sqlite_master WHERE name LIKE '%_v238'"));
    }

    public function testRowsNamingAConnectionOrARunThatIsGoneAreKept(): void
    {
        $this->exec('DROP TABLE mediaserver_order_changes');
        $this->exec('DROP TABLE mediaserver_field_locks');
        $this->exec("CREATE TABLE mediaserver_order_changes (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL, guid TEXT NOT NULL, title TEXT NOT NULL,
            order_before TEXT NOT NULL, order_before_name TEXT NOT NULL, order_after TEXT NOT NULL, order_after_name TEXT NOT NULL, outcome TEXT NOT NULL DEFAULT '',
            outcome_kind TEXT NOT NULL DEFAULT '' CHECK (outcome_kind IN ('', 'good', 'warning')), changed_at TEXT NOT NULL, UNIQUE (connection_id, guid),
            FOREIGN KEY (connection_id) REFERENCES connections(id))");
        $this->exec("CREATE TABLE mediaserver_field_locks (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL, server_id TEXT NOT NULL, show_remote_id TEXT NOT NULL,
            remote_id TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('episode', 'season', 'show')), field TEXT NOT NULL CHECK (field IN ('title', 'summary')), text_hash TEXT NOT NULL,
            job_id INTEGER, locked_at TEXT NOT NULL, UNIQUE (connection_id, remote_id, field), FOREIGN KEY (connection_id) REFERENCES connections(id),
            FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL)");
        // A row deleted outside the app, as the sqlite3 shell does with foreign keys off, leaves these behind.
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO mediaserver_order_changes (id, connection_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
            VALUES (1, 77, 'plex://show/a', 'A', '', 'Library', 'tvdbDvd', 'DVD', 'w')");
        $this->exec("INSERT INTO mediaserver_field_locks (id, connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at)
            VALUES (2, 78, 's', '10', '11', 'episode', 'title', 'h', 999, 'l')");
        $this->exec('PRAGMA foreign_keys = ON');

        self::assertSucceeded((new V239ServerOwnedRecords())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));

        self::assertSame([['id' => 1, 'connection_id' => 77, 'server_id' => '']], $this->rows('SELECT id, connection_id, server_id FROM mediaserver_order_changes'));
        self::assertSame([['id' => 2, 'connection_id' => 78, 'job_id' => 999]], $this->rows('SELECT id, connection_id, job_id FROM mediaserver_field_locks'));
        self::assertSame([['foreign_keys' => 1]], $this->rows('PRAGMA foreign_keys'));
    }

    public function testAFreshSchemaIsLeftAsItIs(): void
    {
        $before = $this->rows("SELECT name, sql FROM sqlite_master WHERE tbl_name IN ('mediaserver_order_changes', 'mediaserver_field_locks') ORDER BY name");

        self::assertSucceeded((new V239ServerOwnedRecords())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));

        self::assertSame($before, $this->rows("SELECT name, sql FROM sqlite_master WHERE tbl_name IN ('mediaserver_order_changes', 'mediaserver_field_locks') ORDER BY name"));
    }
}
