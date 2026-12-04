<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V120ColumnPixelWidths;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/** Every named width in a column preset becomes the pixel width it rendered. */
final class V120ColumnPixelWidthsTest extends TestCase
{
    public function testNamedWidthsBecomePixelWidthsAndEveryOtherWidthIsKept(): void
    {
        $db = $this->database();
        $this->insert($db, 4, 'column', 'Default + Forced', '[{"key":"a","width":"medium","pinned":true},{"key":"b","width":"small"},{"key":"c","width":"max-content"},{"key":"d","width":"auto"}]');
        $this->insert($db, 5, 'column', 'Movie Browser', '[{"key":"a","width":"160px"},{"key":"b","width":"100px"}]');
        $this->insert($db, 6, 'column', 'Every name', '[{"key":"a","width":"tiny"},{"key":"b","width":"Large"},{"key":"c","width":"extra-large"},{"key":"d","width":" extra large "},{"key":"e","width":"xlarge"},{"key":"f","width":"xl"},{"key":"g","width":"fit-content"},{"key":"h","width":"fit content"},{"key":"i"}]');
        $this->insert($db, 7, 'filter', 'Not a column preset', '[{"key":"a","width":"medium"}]');
        $this->insert($db, 8, 'column', 'Broken', 'not json');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('info');
        $result = (new V120ColumnPixelWidths())->apply($db, $this->ddl($db), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('[{"key":"a","width":"160px","pinned":true},{"key":"b","width":"90px"},{"key":"c","width":"max-content"},{"key":"d","width":"auto"}]', $this->config($db, 4));
        self::assertSame('[{"key":"a","width":"160px"},{"key":"b","width":"100px"}]', $this->config($db, 5));
        self::assertSame('[{"key":"a","width":"30px"},{"key":"b","width":"300px"},{"key":"c","width":"600px"},{"key":"d","width":"600px"},{"key":"e","width":"600px"},{"key":"f","width":"600px"},{"key":"g","width":"max-content"},{"key":"h","width":"max-content"},{"key":"i"}]', $this->config($db, 6));
        self::assertSame('[{"key":"a","width":"medium"}]', $this->config($db, 7));
        self::assertSame('not json', $this->config($db, 8));
        $db->close();
    }

    public function testASecondRunChangesNothing(): void
    {
        $db = $this->database();
        $this->insert($db, 4, 'column', 'Default + Forced', '[{"key":"a","width":"medium"}]');
        $step = new V120ColumnPixelWidths();
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());
        $once = $this->config($db, 4);

        $quiet = $this->createMock(LoggerInterface::class);
        $quiet->expects(self::never())->method('info');
        self::assertTrue($step->apply($db, $this->ddl($db), $quiet)->isSuccess());

        self::assertSame($once, $this->config($db, 4));
        $db->close();
    }

    public function testAMissingTableFails(): void
    {
        $db = new SqliteConnection(':memory:');

        $result = (new V120ColumnPixelWidths())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not migrate column preset widths: ', $result->getMessage());
        $db->close();
    }

    private function database(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, config_json TEXT NOT NULL DEFAULT '[]')"));

        return $db;
    }

    private function ddl(SqliteConnection $db): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }

    private function insert(SqliteConnection $db, int $id, string $kind, string $name, string $json): void
    {
        $statement = $db->prepare('INSERT INTO ui_presets (id, kind, name, config_json) VALUES (:id, :kind, :name, :json)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':json', $json, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    private function config(SqliteConnection $db, int $id): string
    {
        return Cast::toString($db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id));
    }
}
