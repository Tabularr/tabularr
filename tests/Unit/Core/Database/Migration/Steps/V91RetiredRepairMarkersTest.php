<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V91RetiredRepairMarkers;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Deletes the seven retired repair done-keys and leaves every other setting alone. */
final class V91RetiredRepairMarkersTest extends TestCase
{
    public function testDeletesOnlyTheRetiredMarkers(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT NOT NULL)'));
        foreach ([...V91RetiredRepairMarkers::KEYS, 'tasks.migration.option_ownership_v1', 'general.theme'] as $key) {
            self::assertTrue($db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('" . $key . "', '1')"));
        }

        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V91RetiredRepairMarkers();
        $ddl = new SchemaDdlOperations($main, $logger);

        self::assertSame(91, $step->targetVersion());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertSame(0, (int) $db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE 'repair.%'"));
        self::assertSame(2, (int) $db->querySingle('SELECT COUNT(*) FROM app_settings'));
    }
}
