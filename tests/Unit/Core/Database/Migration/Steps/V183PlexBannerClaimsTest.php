<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V183PlexBannerClaims;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Library\Models\ArtworkFlags;
use PHPUnit\Framework\TestCase;

/**
 * V183 drops the banner from every Plex row and keeps its poster and fanart. Another media
 * server's banner and a row with no flags stay as they were, and applying it twice changes
 * nothing more.
 */
final class V183PlexBannerClaimsTest extends TestCase
{
    public function testItTargetsOneHundredEightyThree(): void
    {
        self::assertSame(183, (new V183PlexBannerClaims())->targetVersion());
    }

    public function testOnlyPlexLosesItsBanner(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec('CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, service TEXT NOT NULL, artwork_flags INTEGER)'));
        $all = ArtworkFlags::POSTER | ArtworkFlags::BANNER | ArtworkFlags::FANART;
        foreach ([[1, 'plex', $all], [2, 'plex', ArtworkFlags::BANNER], [3, 'jellyfin', $all], [4, 'plex', null]] as [$id, $service, $flags]) {
            self::assertTrue($db->exec("INSERT INTO mediaserver_titles (id, service, artwork_flags) VALUES ({$id}, '{$service}', " . ($flags ?? 'NULL') . ')'));
        }
        $step = new V183PlexBannerClaims();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        self::assertSame(ArtworkFlags::POSTER | ArtworkFlags::FANART, $db->querySingle('SELECT artwork_flags FROM mediaserver_titles WHERE id = 1'));
        self::assertSame(0, $db->querySingle('SELECT artwork_flags FROM mediaserver_titles WHERE id = 2'));
        self::assertSame($all, $db->querySingle('SELECT artwork_flags FROM mediaserver_titles WHERE id = 3'));
        self::assertNull($db->querySingle('SELECT artwork_flags FROM mediaserver_titles WHERE id = 4'));
        $db->close();
    }
}
