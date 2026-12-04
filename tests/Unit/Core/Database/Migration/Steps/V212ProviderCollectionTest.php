<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V176MetadataProviderEpisodes;
use App\Core\Database\Migration\Steps\V206MetadataProviderPlots;
use App\Core\Database\Migration\Steps\V212ProviderCollection;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V212 adds the collection a provider puts a movie in, and makes a TMDB movie asked before it due a
 * fetch. A series, a TheTVDB row, and every stored value and fetch time stay as they are.
 */
final class V212ProviderCollectionTest extends TestCase
{
    public function testItTargetsTwoHundredTwelve(): void
    {
        self::assertSame(212, (new V212ProviderCollection())->targetVersion());
    }

    public function testATmdbMovieForgetsTheLanguageItWasAskedIn(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        foreach ([new V174MetadataProviderTitles(), new V176MetadataProviderEpisodes(), new V206MetadataProviderPlots()] as $earlier) {
            self::assertTrue($earlier->apply($db, $ddl, $logger)->isSuccess());
        }
        self::assertTrue($db->exec("CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT)"));
        self::assertTrue($db->exec("INSERT INTO media_titles (id, kind) VALUES (1, 'movie'), (2, 'series')"));
        foreach ([[1, 5, 'themoviedb'], [1, 6, 'thetvdb'], [2, 5, 'themoviedb']] as [$title, $connection, $service]) {
            self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, asked_language, asked_country, fetched_at, created_at, updated_at)
                VALUES ($title, $connection, '$service', '1', 'source_id', 'Heat', 'en-US', 'US', '2026-11-20 00:00:00', '2026-11-14', '2026-11-14')"));
        }
        $step = new V212ProviderCollection();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $asked = [];
        $read = $db->query('SELECT media_title_id, service, title, asked_language, asked_country, fetched_at, collection FROM metadataprovider_titles ORDER BY id');
        self::assertNotFalse($read);
        while (is_array($row = $read->fetchArray(SQLITE3_NUM))) {
            $asked[] = $row;
        }
        self::assertSame([
            [1, 'themoviedb', 'Heat', null, 'US', '2026-11-20 00:00:00', null],
            [1, 'thetvdb', 'Heat', 'en-US', 'US', '2026-11-20 00:00:00', null],
            [2, 'themoviedb', 'Heat', 'en-US', 'US', '2026-11-20 00:00:00', null],
        ], $asked);
        $db->close();
    }
}
