<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupCopy;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Back Up Database copies the database in a child process, so the run can say how far the copy
 * is while `VACUUM INTO`, one statement that reports nothing, writes it.
 */
final class BackupCopyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->createTemporaryDirectory('backup-copy');
    }

    public function testTheCopyIsWholeAndItsProgressCountsTowardTheDatabasesSize(): void
    {
        $source = $this->folder . '/tabularr.db';
        $db = new SqliteConnection($source);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000) INSERT INTO media_files (file_path) SELECT '/media/show/' || i || '.mkv' FROM n");
        $db->close();
        $target = $this->folder . '/copy.db';
        touch($target);
        $seen = [];

        $copied = (new BackupCopy([PHP_BINARY]))->copy($source, $target, static function (int $done, int $total) use (&$seen): void {
            $seen[] = [$done, $total];
        });

        self::assertNotNull($copied, 'The child started.');
        self::assertTrue($copied->isSuccess(), $copied->getMessage());
        $copy = new SqliteConnection($target);
        self::assertSame(20000, $copy->querySingle('SELECT COUNT(*) FROM media_files'));
        $copy->close();
        self::assertNotSame([], $seen, 'The progress is reported at least when the copy ends.');
        $last = end($seen);
        self::assertNotFalse($last);
        self::assertSame((int) filesize($source), $last[1]);
        self::assertSame($last[1], $last[0], 'The copy ends at its whole size.');
    }

    public function testACopyThatFailsSaysWhy(): void
    {
        $source = $this->folder . '/not-a-database.db';
        file_put_contents($source, str_repeat('not SQLite ', 100));
        $target = $this->folder . '/copy.db';
        touch($target);

        $copied = (new BackupCopy([PHP_BINARY]))->copy($source, $target, static function (): void {});

        self::assertNotNull($copied);
        self::assertTrue($copied->isFailure());
        self::assertStringContainsString('Failed to create database backup:', $copied->getMessage());
        self::assertStringContainsString('not a database', $copied->getMessage());
    }

    public function testAChildThatCannotStartAsksForTheCopyInProcess(): void
    {
        $copied = (new BackupCopy([$this->folder . '/no-such-php.exe']))->copy($this->folder . '/a.db', $this->folder . '/b.db', static function (): void {});

        self::assertNull($copied);
    }
}
