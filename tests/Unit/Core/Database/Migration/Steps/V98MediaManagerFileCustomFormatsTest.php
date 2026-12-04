<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V98MediaManagerFileCustomFormats;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationV81Fixture;

/**
 * V98 moves each file's custom format ids into `mediamanager_file_custom_formats`.
 *
 * The v97 shape comes from the v81 fixture walked through the real steps before V98, and the
 * step runs against a real SQLite engine with foreign keys on.
 */
final class V98MediaManagerFileCustomFormatsTest extends TestCase
{
    private const string NOW = '2026-09-26 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 98) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES
            (1, 'sonarr', 'Sonarr', 'sonarr_main'), (2, 'radarr', 'Radarr', 'radarr_main')");
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/tv/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}'), (2, '/tv/b.mkv', 'b.mkv', 'mkv', 1, 1, '{$now}'),
            (3, '/mv/c.mkv', 'c.mkv', 'mkv', 1, 1, '{$now}'), (4, '/mv/d.mkv', 'd.mkv', 'mkv', 1, 1, '{$now}')");
        // Remote id 7 names a different format on each connection.
        $this->exec("INSERT INTO servarr_custom_formats (id, connection_id, custom_format_id, name) VALUES
            (1, 1, 7, 'x265'), (2, 1, 8, 'HDR'), (3, 2, 7, 'DV')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinetyEight(): void
    {
        self::assertSame(98, (new V98MediaManagerFileCustomFormats())->targetVersion());
    }

    public function testEachIdBecomesARowOfItsConnectionsFormatInListOrder(): void
    {
        $this->file(10, 1, 1, '[8,7]');
        $this->file(11, 3, 2, '[7]');
        $this->file(12, 2, 1, '[]');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('10:2:1,10:1:2,11:3:1', $this->links());
    }

    public function testAnIdWithNoFormatRowIsDroppedAndTheRestKept(): void
    {
        $this->file(10, 1, 1, '[99,8]');
        $this->file(11, 2, 1, 'not json');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('10:2:2', $this->links());
        self::assertSame(2, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM mediamanager_files')));
    }

    public function testARepeatedIdKeepsItsFirstPosition(): void
    {
        $this->file(10, 1, 1, '[7,8,7]');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('10:1:1,10:2:2', $this->links());
    }

    public function testTheColumnIsGoneAndTheFileRowsKeepTheirValues(): void
    {
        $this->file(10, 1, 1, '[7]');

        self::assertTrue($this->apply()->isSuccess());

        self::assertStringNotContainsString('custom_formats_json', $this->tableSql('mediamanager_files'));
        $row = $this->db->querySingle('SELECT id, media_file_id, connection_id, remote_file_id, quality_name, custom_format_score FROM mediamanager_files', true);
        self::assertSame(['id' => 10, 'media_file_id' => 1, 'connection_id' => 1, 'remote_file_id' => 'r10', 'quality_name' => 'WEBDL-1080p', 'custom_format_score' => 25], $row);
        foreach (['idx_mediamanager_files_media_file_id', 'idx_mediamanager_files_remote_file_id', 'idx_mediamanager_file_custom_formats_format'] as $index) {
            self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '" . $index . "'")), $index);
        }
    }

    public function testAnIdTheOldTableIssuedIsNeverIssuedAgain(): void
    {
        $this->file(10, 1, 1, '[]');
        $this->file(20, 2, 1, '[]');
        $this->exec('DELETE FROM mediamanager_files WHERE id = 20');

        self::assertTrue($this->apply()->isSuccess());

        $this->file(null, 2, 1, '');
        self::assertSame(21, RowCast::int($this->db->querySingle('SELECT id FROM mediamanager_files WHERE media_file_id = 2')));
    }

    public function testDeletingAFileRowOrAFormatRowDeletesItsLinks(): void
    {
        $this->file(10, 1, 1, '[7,8]');
        $this->file(11, 2, 1, '[8]');
        self::assertTrue($this->apply()->isSuccess());

        $this->exec('DELETE FROM mediamanager_files WHERE id = 10');
        self::assertSame('11:2:1', $this->links());

        $this->exec('DELETE FROM servarr_custom_formats WHERE id = 2');
        self::assertSame('', $this->links());
    }

    public function testStatisticsAreCarriedAndTheNewTableIsAnalyzed(): void
    {
        $this->file(10, 1, 1, '[7,8]');
        $this->exec('ANALYZE');
        $this->exec("DELETE FROM sqlite_stat1 WHERE tbl = 'mediamanager_files'");
        $this->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
            ('mediamanager_files', NULL, '625732'),
            ('mediamanager_files', 'idx_mediamanager_files_media_file_id', '625732 1'),
            ('mediamanager_files', 'idx_mediamanager_files_gone', '9 1')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame('625732', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'mediamanager_files' AND idx IS NULL"));
        self::assertSame('625732 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_mediamanager_files_media_file_id'"));
        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE idx = 'idx_mediamanager_files_gone'")));
        self::assertSame('2 1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_mediamanager_file_custom_formats_format'"));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->file(10, 1, 1, '[7]');
        self::assertTrue($this->apply()->isSuccess());
        $before = $this->links();

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame($before, $this->links());
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function refusedMigrationSteps(): iterable
    {
        yield 'begin' => [SQLite3::TRANSACTION, 'BEGIN', 'Could not begin transaction'];
        yield 'staging' => [SQLite3::CREATE_TEMP_TABLE, 'v98_custom_formats', 'Could not stage the custom formats'];
        yield 'rebuild' => [SQLite3::DROP_TABLE, 'mediamanager_files', 'Could not rebuild mediamanager_files'];
        yield 'index' => [SQLite3::CREATE_INDEX, 'idx_mediamanager_files_media_file_id', 'Could not index mediamanager_files'];
        yield 'links' => [SQLite3::CREATE_TABLE, 'mediamanager_file_custom_formats', 'Could not fill mediamanager_file_custom_formats'];
        yield 'commit' => [SQLite3::TRANSACTION, 'COMMIT', 'Could not commit transaction'];
    }

    #[DataProvider('refusedMigrationSteps')]
    public function testARefusedStepRollsBackTheFileRowsAndCanBeRetried(int $action, string $object, string $message): void
    {
        $this->file(10, 1, 1, '[7,8,7]');
        $before = $this->tableSql('mediamanager_files');
        $this->db->setAuthorizer(static fn(int $candidate, ?string $name): int
            => $candidate === $action && $name === $object ? SQLite3::DENY : SQLite3::OK);
        try {
            $result = $this->apply();
            self::assertTrue($result->isDatabaseFailure());
            self::assertStringContainsString($message, $result->getMessage());
            self::assertSame([$before, '[7,8,7]'], [
                $this->tableSql('mediamanager_files'),
                $this->db->querySingle('SELECT custom_formats_json FROM mediamanager_files WHERE id = 10'),
            ]);
            $this->db->setAuthorizer(null);
            self::assertTrue($this->apply()->isSuccess());
            self::assertSame('10:1:1,10:2:2', $this->links());
        } finally {
            $this->db->setAuthorizer(null);
        }
    }

    /** Inserts a file row, before the step with its JSON list and after it without one. */
    private function file(?int $id, int $mediaFileId, int $connectionId, string $customFormatsJson): void
    {
        $now = self::NOW;
        $hasColumn = str_contains($this->tableSql('mediamanager_files'), 'custom_formats_json');
        $this->exec(sprintf(
            "INSERT INTO mediamanager_files (id, media_file_id, connection_id, service, remote_file_id, quality_name, custom_format_score, %s created_at, updated_at)
             VALUES (%s, %d, %d, 'sonarr', 'r%s', 'WEBDL-1080p', 25, %s '%s', '%s')",
            $hasColumn ? 'custom_formats_json,' : '',
            $id === null ? 'NULL' : (string) $id,
            $mediaFileId,
            $connectionId,
            $id === null ? 'new' : (string) $id,
            $hasColumn ? "'" . $customFormatsJson . "'," : '',
            $now,
            $now,
        ));
    }

    /** Every link as `file:format:position`, in file and position order. */
    private function links(): string
    {
        return RowCast::string($this->db->querySingle(
            "SELECT COALESCE(GROUP_CONCAT(link, ','), '') FROM (SELECT mediamanager_file_id || ':' || servarr_custom_format_id || ':' || position AS link
               FROM mediamanager_file_custom_formats ORDER BY mediamanager_file_id, position)",
        ));
    }

    /** @return Result<mixed> */
    private function applyStep(MigrationStep $step): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        return $this->applyStep(new V98MediaManagerFileCustomFormats());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    private function tableSql(string $table): string
    {
        return RowCast::string($this->db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'"));
    }
}
