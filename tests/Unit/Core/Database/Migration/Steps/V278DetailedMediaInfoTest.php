<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V278DetailedMediaInfo;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * V278 indexes the rows a fast MediaInfo read wrote and deletes the setting MediaInfo Parse
 * Speed, with a warning for an install that had chosen the detailed read during the scan.
 */
final class V278DetailedMediaInfoTest extends TestCase
{
    public function testItTargetsTwoHundredSeventySix(): void
    {
        self::assertSame(278, (new V278DetailedMediaInfo())->targetVersion());
    }

    /** @return iterable<string, array{string|null, bool}> */
    public static function storedSpeeds(): iterable
    {
        yield 'Standard was chosen' => ['0.5', true];
        yield 'Fast was chosen' => ['0', false];
        yield 'nothing was chosen' => [null, false];
    }

    #[DataProvider('storedSpeeds')]
    public function testTheOldSettingIsDeletedAndOnlyAStandardChoiceIsWarnedAbout(?string $stored, bool $warns): void
    {
        $db = $this->database();
        $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('scan.other', 'kept')");
        if ($stored !== null) {
            $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.mediainfo_parse_speed', '" . $stored . "')");
        }
        $logger = new SpyLogger();
        $step = new V278DetailedMediaInfo();

        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());
        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess(), 'The step applies twice.');

        self::assertSame(['scan.other'], $this->column($db, 'SELECT setting_key FROM app_settings ORDER BY setting_key'));
        $warnings = array_values(array_filter($logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'set Detailed MediaInfo to During the Scan')));
        self::assertCount($warns ? 1 : 0, $warnings);
        $db->close();
    }

    public function testTheIndexHoldsOnlyTheRowsAFastReadWrote(): void
    {
        $db = $this->database();
        $db->exec("INSERT INTO mediainfo_general_tracks (id, media_file_id, parse_speed) VALUES (1, 10, '0'), (2, 11, '0.5'), (3, 12, NULL)");

        self::assertTrue((new V278DetailedMediaInfo())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(
            ["CREATE INDEX idx_mediainfo_general_tracks_fast_read ON mediainfo_general_tracks(media_file_id) WHERE parse_speed = '0'"],
            $this->column($db, "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = 'idx_mediainfo_general_tracks_fast_read'"),
        );
        self::assertSame(['10'], $this->column($db, "SELECT media_file_id FROM mediainfo_general_tracks INDEXED BY idx_mediainfo_general_tracks_fast_read WHERE parse_speed = '0'"));
        $db->close();
    }

    private function database(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec(
            'CREATE TABLE mediainfo_general_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, parse_speed TEXT);
             CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, deleted_at TEXT);',
        ));

        return $db;
    }

    private function ddl(SqliteConnection $db): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }

    /** @return list<string> */
    private function column(SqliteConnection $db, string $sql): array
    {
        $values = [];
        $rows = $db->query($sql);
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = Cast::toString($row[0]);
        }

        return $values;
    }
}
