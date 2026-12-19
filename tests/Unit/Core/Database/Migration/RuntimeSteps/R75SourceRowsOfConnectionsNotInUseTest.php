<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R75SourceRowsOfConnectionsNotInUse;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step owes a plain merge, once, of each title that a media manager or media server connection
 * which is off, deleted, or missing holds a title, season, or episode row of, keeps what a title
 * already owed, and leaves the titles that only connections in use hold.
 */
final class R75SourceRowsOfConnectionsNotInUseTest extends TestCase
{
    public function testTheTitlesOfConnectionsNotInUseOweAPlainMergeOnce(): void
    {
        $main = $this->main();
        $step = new R75SourceRowsOfConnectionsNotInUse();
        self::assertSame(75, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        $owed = [];
        foreach (range(1, 8) as $title) {
            $row = $main->querySingle("SELECT written_seq || '/' || detail FROM scan_owed_work_items WHERE reason = 'title-merge' AND subject_id = " . $title);
            $owed[$title] = is_string($row) ? $row : null;
        }
        self::assertSame(
            [1 => '4/0', 2 => '4/0', 3 => '4/0', 4 => '4/0', 5 => '4/0', 6 => null, 7 => '3/1', 8 => null],
            $owed,
            'Titles 1 to 5 rest on a Sonarr or Plex connection that is off, deleted, or missing, by a title, a season, or an episode, '
            . 'title 6 only on connections in use, title 7 was already owed, and title 8 only on a metadata provider that is off, which step 73 owed.',
        );
        $main->close();
    }

    /** A main database without the source tables has nothing to owe. */
    public function testAMainDatabaseWithoutSourceRowsOwesNothing(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R75SourceRowsOfConnectionsNotInUse())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $main->close();
    }

    private function main(): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $tables = [];
        foreach (['mediamanager', 'mediaserver'] as $prefix) {
            $tables[] = "CREATE TABLE {$prefix}_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL)";
            $tables[] = "CREATE TABLE {$prefix}_volumes (id INTEGER PRIMARY KEY, media_volume_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL)";
            $tables[] = "CREATE TABLE {$prefix}_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL)";
        }
        foreach ([
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)',
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY)',
            'CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)',
            'CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)',
            'CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL)',
            'CREATE TABLE scan_owed_sequences (name TEXT PRIMARY KEY, value INTEGER NOT NULL) WITHOUT ROWID',
            "INSERT INTO scan_owed_sequences (name, value) VALUES ('scan_owed_work_items', 3)",
            "CREATE TABLE scan_owed_work_items (id INTEGER PRIMARY KEY, reason TEXT NOT NULL, source TEXT NOT NULL DEFAULT '', subject_id INTEGER NOT NULL DEFAULT 0,
                subject_path TEXT NOT NULL DEFAULT '', detail TEXT, attempts INTEGER NOT NULL DEFAULT 0, due_at TEXT, written_at TEXT NOT NULL, written_seq INTEGER NOT NULL,
                UNIQUE (reason, source, subject_id, subject_path))",
            ...$tables,
            "INSERT INTO connections (id, type, enabled, deleted_at) VALUES (1, 'sonarr', 0, NULL), (2, 'plex', 1, '2026-11-01 00:00:00'), (4, 'sonarr', 1, NULL), (5, 'plex', 1, NULL), (6, 'themoviedb', 0, NULL)",
            'INSERT INTO media_titles (id) VALUES (1), (2), (3), (4), (5), (6), (7), (8)',
            'INSERT INTO media_volumes (id, media_title_id) VALUES (40, 4), (60, 6)',
            'INSERT INTO media_entries (id, media_title_id) VALUES (50, 5), (61, 6)',
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service) VALUES (1, 1, 'sonarr'), (1, 4, 'sonarr'), (6, 4, 'sonarr'), (7, 1, 'sonarr'), (9, 1, 'sonarr')",
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service) VALUES (2, 2, 'plex'), (3, 3, 'plex'), (6, 5, 'plex')",
            "INSERT INTO mediamanager_volumes (media_volume_id, connection_id, service) VALUES (40, 1, 'sonarr'), (60, 4, 'sonarr')",
            "INSERT INTO mediaserver_entries (media_entry_id, connection_id, service) VALUES (50, 2, 'plex'), (61, 5, 'plex')",
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service) VALUES (8, 6, 'themoviedb')",
            "INSERT INTO scan_owed_work_items (reason, subject_id, detail, written_at, written_seq) VALUES ('title-merge', 7, '1', '2026-11-01 00:00:00', 3)",
        ] as $sql) {
            self::assertTrue($main->exec($sql), $sql);
        }

        return $main;
    }
}
