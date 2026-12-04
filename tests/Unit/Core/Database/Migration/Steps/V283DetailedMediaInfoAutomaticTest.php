<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V283DetailedMediaInfoAutomatic;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaInfo\DetailedMediaInfoMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * V283 moves an install whose Detailed MediaInfo holds After a Fast Scan to Automatic, and keeps
 * the other choices and every other setting.
 */
final class V283DetailedMediaInfoAutomaticTest extends TestCase
{
    public function testItTargetsTwoHundredEightyThree(): void
    {
        self::assertSame(283, (new V283DetailedMediaInfoAutomatic())->targetVersion());
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function storedChoices(): iterable
    {
        yield 'After a Fast Scan moves to Automatic' => ['after', 'auto'];
        yield 'Fast Scan Only is kept' => ['never', 'never'];
        yield 'During the Scan is kept' => ['scan', 'scan'];
        yield 'no choice stays no choice' => [null, null];
    }

    #[DataProvider('storedChoices')]
    public function testAfterAFastScanMovesToAutomaticAndTheOtherChoicesStay(?string $stored, ?string $after): void
    {
        $db = $this->database();
        $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('scan.other', 'after')");
        if ($stored !== null) {
            $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('scan.detailed_mediainfo', '" . $stored . "')");
        }
        $step = new V283DetailedMediaInfoAutomatic();
        $ddl = $this->ddl($db);

        self::assertTrue($step->apply($db, $ddl, self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($db, $ddl, self::createStub(LoggerInterface::class))->isSuccess(), 'The step applies twice.');

        self::assertSame($after === null ? [] : [$after], $this->column($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'scan.detailed_mediainfo'"));
        self::assertSame(['after'], $this->column($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'scan.other'"));
        $db->close();
    }

    public function testTheNewValueIsTheStoredValueOfAutomatic(): void
    {
        self::assertSame(DetailedMediaInfoMode::Automatic->value, V283DetailedMediaInfoAutomatic::AUTOMATIC);
        self::assertSame(DetailedMediaInfoMode::SETTING, V283DetailedMediaInfoAutomatic::KEY);
        self::assertNull(DetailedMediaInfoMode::tryFrom(V283DetailedMediaInfoAutomatic::RETIRED_VALUE));
    }

    private function database(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec(
            'CREATE TABLE app_settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL, setting_value TEXT NOT NULL, deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);',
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
