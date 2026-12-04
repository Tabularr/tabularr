<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V176MetadataProviderEpisodes;
use App\Core\Database\Migration\Steps\V206MetadataProviderPlots;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V206 adds the plots, the tagline, the episode crew, and what a row was asked with. A stored row
 * keeps its data and its fetch time, and applying it twice changes nothing more.
 */
final class V206MetadataProviderPlotsTest extends TestCase
{
    public function testItTargetsTwoHundredSix(): void
    {
        self::assertSame(206, (new V206MetadataProviderPlots())->targetVersion());
    }

    public function testTheColumnsArriveEmptyAndAStoredRowIsLeftAsItIs(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue((new V174MetadataProviderTitles())->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue((new V176MetadataProviderEpisodes())->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at)
            VALUES (1, 5, 'thetvdb', '1', 'source_id', 'Heat', '2026-11-20 00:00:00', '2026-11-14', '2026-11-14')"));
        $step = new V206MetadataProviderPlots();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        foreach ([
            'metadataprovider_titles'  => ['summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key'],
            'metadataprovider_volumes' => ['summary_id'],
            'metadataprovider_entries' => ['summary_id', 'directors_json', 'writers_json'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                self::assertTrue($ddl->columnExists($table, $column), $table . '.' . $column);
            }
        }
        self::assertSame(
            ['Heat', '2026-11-20 00:00:00', null, null, null, null, null, null, null],
            array_values((array) $db->querySingle('SELECT title, fetched_at, summary_id, tagline, asked_language, asked_country, own_key, episodes_asked_language, episodes_own_key FROM metadataprovider_titles', true)),
        );
        $db->close();
    }
}
