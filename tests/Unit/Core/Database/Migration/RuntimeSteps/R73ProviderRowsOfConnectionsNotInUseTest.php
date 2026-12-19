<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R73ProviderRowsOfConnectionsNotInUse;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step owes a plain merge of each title that a provider connection which is off, deleted, or
 * missing holds a row of, once, keeps what a title already owed, and leaves the titles that only
 * connections in use hold.
 */
final class R73ProviderRowsOfConnectionsNotInUseTest extends TestCase
{
    public function testTheTitlesOfConnectionsNotInUseOweAPlainMergeOnce(): void
    {
        $main = $this->main();
        $step = new R73ProviderRowsOfConnectionsNotInUse();
        self::assertSame(73, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        $owed = [];
        foreach ([1, 2, 3, 4, 5] as $title) {
            $row = $main->querySingle("SELECT written_seq || '/' || detail FROM scan_owed_work_items WHERE reason = 'title-merge' AND subject_id = " . $title);
            $owed[$title] = is_string($row) ? $row : null;
        }
        self::assertSame([1 => '4/0', 2 => '4/0', 3 => '4/0', 4 => null, 5 => '3/1'], $owed, 'Titles 1 to 3 rest on a connection that is off, deleted, or missing, title 4 only on one in use, and title 5 already owed.');
        $main->close();
    }

    /** A main database without the provider tables has nothing to owe. */
    public function testAMainDatabaseWithoutProviderRowsOwesNothing(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R73ProviderRowsOfConnectionsNotInUse())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $main->close();
    }

    private function main(): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)',
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY)',
            'CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL)',
            'CREATE TABLE scan_owed_sequences (name TEXT PRIMARY KEY, value INTEGER NOT NULL) WITHOUT ROWID',
            "INSERT INTO scan_owed_sequences (name, value) VALUES ('scan_owed_work_items', 3)",
            "CREATE TABLE scan_owed_work_items (id INTEGER PRIMARY KEY, reason TEXT NOT NULL, source TEXT NOT NULL DEFAULT '', subject_id INTEGER NOT NULL DEFAULT 0,
                subject_path TEXT NOT NULL DEFAULT '', detail TEXT, attempts INTEGER NOT NULL DEFAULT 0, due_at TEXT, written_at TEXT NOT NULL, written_seq INTEGER NOT NULL,
                UNIQUE (reason, source, subject_id, subject_path))",
            "INSERT INTO connections (id, type, enabled, deleted_at) VALUES (1, 'themoviedb', 0, NULL), (2, 'themoviedb', 1, '2026-11-01 00:00:00'), (4, 'themoviedb', 1, NULL)",
            'INSERT INTO media_titles (id) VALUES (1), (2), (3), (4), (5)',
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service) VALUES (1, 1, 'themoviedb'), (1, 4, 'themoviedb'), (2, 2, 'themoviedb'), (3, 3, 'themoviedb'), (4, 4, 'themoviedb'), (5, 1, 'themoviedb'), (9, 1, 'themoviedb')",
            "INSERT INTO scan_owed_work_items (reason, subject_id, detail, written_at, written_seq) VALUES ('title-merge', 5, '1', '2026-11-01 00:00:00', 3)",
        ] as $sql) {
            self::assertTrue($main->exec($sql), $sql);
        }

        return $main;
    }
}
