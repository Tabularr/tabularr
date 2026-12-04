<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V177MetadataProviderArtwork;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

/**
 * V177 adds the provider row's artwork columns and the provider credit columns, and moves a row
 * fetched before it back past the refetch age, so the daily refresh fetches its artwork. A row
 * already that old or never fetched keeps its time, and applying it twice changes nothing more.
 */
final class V177MetadataProviderArtworkTest extends TestCase
{
    public function testItTargetsOneHundredSeventySeven(): void
    {
        self::assertSame(177, (new V177MetadataProviderArtwork())->targetVersion());
    }

    public function testTheColumnsArriveAndAFetchedRowIsDueForTheRefresh(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec('CREATE TABLE media_title_people (id INTEGER PRIMARY KEY, media_title_id INTEGER, person_id INTEGER, role_kind TEXT, updated_at TEXT)'));
        self::assertTrue((new V174MetadataProviderTitles())->apply($db, $ddl, $logger)->isSuccess());
        $recent = DbClock::fromTimestamp(time() - 86400);
        $ancient = DbClock::fromTimestamp(time() - 170 * 86400);
        foreach ([[1, "'{$recent}'"], [2, "'{$ancient}'"], [3, 'NULL']] as [$title, $fetched]) {
            self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES ({$title}, 3, 'themoviedb', '{$title}', 'source_id', {$fetched}, '2026-11-13', '2026-11-13')"));
        }
        $step = new V177MetadataProviderArtwork();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $moved = Cast::toString($db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        foreach (['poster_path', 'backdrop_path', 'artwork_flags'] as $column) {
            self::assertTrue($ddl->columnExists('metadataprovider_titles', $column), $column);
        }
        foreach (['provider_connection_id', 'provider_person_id', 'provider_photo_path'] as $column) {
            self::assertTrue($ddl->columnExists('media_title_people', $column), $column);
        }
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_media_title_people_provider'"));
        $age = (int) round((time() - (int) DbClock::parse($moved)) / 86400);
        self::assertSame(SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + 1, $age);
        self::assertSame($moved, $db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame($ancient, $db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 2'));
        self::assertNull($db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 3'));
        $db->close();
    }
}
