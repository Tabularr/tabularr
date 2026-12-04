<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V174 creates the provider title and user choice tables, one row per title and connection, and applying it twice changes nothing. */
final class V174MetadataProviderTitlesTest extends TestCase
{
    public function testItTargetsOneHundredSeventyFour(): void
    {
        self::assertSame(174, (new V174MetadataProviderTitles())->targetVersion());
    }

    public function testTheTablesHoldOneRowPerTitleAndConnection(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V174MetadataProviderTitles();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(2, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'
            AND name IN ('metadataprovider_titles', 'metadataprovider_title_choices')"));
        $insert = "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
            VALUES (7, 3, 'themoviedb', '603', 'source_id', '2026-11-13', '2026-11-13')";
        $db->exec($insert);
        @$db->exec($insert);
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM metadataprovider_titles'), 'A second row for the same title and connection is refused.');
        self::assertFalse(@$db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at)
            VALUES (8, 3, 'themoviedb', '604', 'guess', '2026-11-13', '2026-11-13')"), 'An unknown match kind is refused.');
        $db->close();
    }
}
