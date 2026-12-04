<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V176MetadataProviderEpisodes;
use App\Core\Database\Migration\Steps\V182MetadataProviderImages;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

/**
 * V182 adds a title's banner, a season's poster and an episode's still, and moves a row fetched
 * before it back past the refetch age, so the daily refresh fetches them. A row already that old
 * or never fetched keeps its time, and applying it twice changes nothing more.
 */
final class V182MetadataProviderImagesTest extends TestCase
{
    public function testItTargetsOneHundredEightyTwo(): void
    {
        self::assertSame(182, (new V182MetadataProviderImages())->targetVersion());
    }

    public function testTheColumnsArriveAndAFetchedRowIsDueForTheRefresh(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue((new V174MetadataProviderTitles())->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue((new V176MetadataProviderEpisodes())->apply($db, $ddl, $logger)->isSuccess());
        $recent = DbClock::fromTimestamp(time() - 86400);
        $ancient = DbClock::fromTimestamp(time() - 170 * 86400);
        foreach ([[1, "'{$recent}'"], [2, "'{$ancient}'"], [3, 'NULL']] as [$title, $fetched]) {
            self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES ({$title}, 5, 'thetvdb', '{$title}', 'source_id', {$fetched}, '2026-11-14', '2026-11-14')"));
        }
        $step = new V182MetadataProviderImages();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $moved = Cast::toString($db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        self::assertTrue($ddl->columnExists('metadataprovider_titles', 'banner_path'));
        self::assertTrue($ddl->columnExists('metadataprovider_volumes', 'poster_path'));
        self::assertTrue($ddl->columnExists('metadataprovider_entries', 'still_path'));
        $age = (int) round((time() - (int) DbClock::parse($moved)) / 86400);
        self::assertSame(SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + 1, $age);
        self::assertSame($moved, $db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame($ancient, $db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 2'));
        self::assertNull($db->querySingle('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 3'));
        $db->close();
    }
}
