<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupFileProbe;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Only a file whose tables were read and are not this app's is another program's. */
final class BackupFileProbeTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('backup-probe');
    }

    public function testTheTablesInsideDecide(): void
    {
        self::assertTrue($this->isOwn($this->database('own.db', ['media_files', 'app_settings'])));
        self::assertTrue($this->isOwn($this->compressed($this->database('own2.db', ['media_files', 'app_settings']))));
        self::assertFalse($this->isOwn($this->database('foreign.db', ['app_settings', 'songs'])));
        self::assertFalse($this->isOwn($this->compressed($this->database('foreign2.db', ['app_settings', 'songs']))));
    }

    public function testAFileThatIsNoDatabaseIsAnotherPrograms(): void
    {
        foreach (['notes.db' => 'plain text', 'notes.db.gz' => 'plain text', 'empty.db' => '', 'short.db' => 'SQ'] as $name => $bytes) {
            file_put_contents($this->dir . '/' . $name, $bytes);
            self::assertFalse($this->isOwn($this->dir . '/' . $name), $name);
        }
    }

    /** An archive cut off before its tables may be an own backup a copy stopped partway. */
    public function testAnArchiveCutOffEarlyIsUnknown(): void
    {
        $path = $this->compressed($this->database('own.db', ['media_files', 'app_settings']));
        file_put_contents($path, substr((string) file_get_contents($path), 0, 40));

        self::assertNull($this->isOwn($path));
    }

    public function testAMissingFileIsUnknown(): void
    {
        self::assertNull($this->isOwn($this->dir . '/gone.db'));
        self::assertNull($this->isOwn($this->dir . '/gone.db.gz'));
    }

    private function isOwn(string $path): ?bool
    {
        return (new BackupFileProbe(new DatabaseFileInspector(self::createStub(LoggerInterface::class))))->isOwn($path);
    }

    /** @param list<string> $tables */
    private function database(string $name, array $tables): string
    {
        $path = $this->dir . '/' . $name;
        $db = new SqliteConnection($path);
        foreach ($tables as $table) {
            $db->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
        }
        $db->close();

        return $path;
    }

    private function compressed(string $path): string
    {
        self::assertTrue(GzipFile::compress($path, $path . GzipFile::SUFFIX, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));

        return $path . GzipFile::SUFFIX;
    }

    /** A read that fails after a good open says nothing of what the file holds. */
    public function testAReadThatFailsIsUnknown(): void
    {
        $path = $this->database('locked.db', ['media_files']);
        $unreadable = $path . '.unreadable';
        $this->failReads($unreadable);

        $holds = (new \ReflectionMethod(BackupFileProbe::class, 'streamHoldsOwnTables'))
            ->invoke(null, $path, "SQLite format 3\0", static fn(): mixed => fopen($unreadable, 'rb'));
        $this->letReadsThrough();

        self::assertNull($holds);
    }
}
