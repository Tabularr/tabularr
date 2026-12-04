<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V118ReleaseOverrides;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Library\Release\ReleaseFacts;
use PHPUnit\Framework\TestCase;

final class V118ReleaseOverridesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testPreviouslyEditedRowsKeepTheirValuesAndParsedRowsRemainUnoverridden(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE media_file_releases (media_file_id INTEGER PRIMARY KEY, release_group TEXT, proper INTEGER, edited_at TEXT)'));
        self::assertTrue($db->exec("INSERT INTO media_file_releases VALUES (1, NULL, 0, '2026-10-03'), (2, 'PARSED', 1, NULL)"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V118ReleaseOverrides();
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $edited = $db->querySingle('SELECT * FROM media_file_releases WHERE media_file_id = 1', true);
        self::assertIsArray($edited);
        /** @var array<string, mixed> $edited */
        $facts = self::assertSucceeded(ReleaseFacts::fromRow($edited));
        self::assertNull($facts->releaseGroup);
        self::assertFalse($facts->proper);
        self::assertContains('release_group', $facts->overrides);
        self::assertContains('proper', $facts->overrides);
        self::assertNotContains('notes', $facts->overrides);
        self::assertSame('[]', $db->querySingle('SELECT overrides_json FROM media_file_releases WHERE media_file_id = 2'));
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertSame($edited, $db->querySingle('SELECT * FROM media_file_releases WHERE media_file_id = 1', true));
        $db->close();
    }
}
