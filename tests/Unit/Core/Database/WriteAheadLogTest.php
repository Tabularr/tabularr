<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFreeSpace;
use App\Core\Database\WriteAheadLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A VACUUM that fails, as on a full disk, leaves no log behind that keeps the disk full. */
final class WriteAheadLogTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('write-ahead-log') . '/tabularr.db';
        $this->db = new SqliteConnection($this->file);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('CREATE TABLE filler (value BLOB)');
        $this->db->exec('INSERT INTO filler VALUES (randomblob(300000))');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFailedVacuumGivesTheLogBackAndSaysWhy(): void
    {
        self::assertGreaterThan(300_000, $this->logBytes());
        $failure = WriteAheadLog::vacuum($this->db, SqliteFreeSpace::MAIN_SCHEMA);
        self::assertNull($failure);
        $this->db->close();
        // Its VACUUM writes to the log and then fails, as one does that runs out of room.
        $this->db = new class ($this->file) extends SqliteConnection {
            public function exec(string $query): bool
            {
                if ($query !== 'VACUUM') {
                    return parent::exec($query);
                }

                return parent::exec('INSERT INTO filler VALUES (randomblob(300000))') && @parent::exec('INSERT INTO missing VALUES (1)');
            }
        };

        self::assertSame('no such table: missing', WriteAheadLog::vacuum($this->db, SqliteFreeSpace::MAIN_SCHEMA));

        self::assertSame(0, $this->logBytes());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM filler'));
    }

    private function logBytes(): int
    {
        clearstatcache();

        return (int) filesize($this->file . '-wal');
    }
}
