<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V143RenamePresetEdits;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/** Rename presets lose only edits, and queued plans keep their stored shape. */
final class V143RenamePresetEditsTest extends TestCase
{
    public function testOnlyRenamePresetEditsAreRemoved(): void
    {
        $db = $this->fixture();
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $step = new V143RenamePresetEdits();
        self::assertSame(143, $step->targetVersion());
        for ($i = 0; $i < 2; $i++) {
            $result = $step->apply($db, new SchemaDdlOperations($library, $logger), $logger);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
        self::assertSame('{"mode":"current_name","rules":{"prefix":"x"}}', $db->querySingle('SELECT config_json FROM ui_presets WHERE id=1'));
        self::assertSame('{ "rules":{} }', $db->querySingle('SELECT config_json FROM ui_presets WHERE id=2'));
        self::assertSame('{"edits":null}', $db->querySingle('SELECT config_json FROM ui_presets WHERE id=3'));
        self::assertSame('broken', $db->querySingle('SELECT config_json FROM ui_presets WHERE id=4'));
        self::assertSame('{"edits":{}}', $db->querySingle('SELECT plan_json FROM jobs'));
        self::assertSame('{}', $db->querySingle('SELECT config_json FROM ui_presets WHERE id=5'));
    }

    public function testFailedRewriteLeavesTheDatabaseUnchanged(): void
    {
        $db = $this->fixture();
        $before = MigrationDatabaseSnapshot::read($db);
        $db->failNext('prepare', 'UPDATE ui_presets');
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $result = (new V143RenamePresetEdits())->apply($db, new SchemaDdlOperations($library, $logger), $logger);
        self::assertTrue($result->isFailure());
        self::assertSame($before, MigrationDatabaseSnapshot::read($db));
    }

    private function fixture(): MigrationFailureConnection
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->exec(<<<'SQL'
            CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT, config_json TEXT);
            CREATE TABLE jobs (plan_json TEXT);
            INSERT INTO ui_presets VALUES
                (1, 'rename', '{"mode":"current_name","rules":{"prefix":"x"},"edits":{"items":[{}]}}'),
                (2, 'rename', '{ "rules":{} }'),
                (3, 'filter', '{"edits":null}'),
                (4, 'rename', 'broken'),
                (5, 'rename', '{"edits":null}');
            INSERT INTO jobs VALUES ('{"edits":{}}');
            SQL);
        return $db;
    }
}
