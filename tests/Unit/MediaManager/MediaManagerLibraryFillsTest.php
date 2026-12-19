<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\LibraryRepository;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerLibraryFills;
use App\MediaManager\Repositories\MediaManagerLibraryFillRepository;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A media manager bound to a library after the library's first scan owes a read of every title
 * it holds no row for, once, and the owed reads carry the fill from there.
 */
final class MediaManagerLibraryFillsTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $db = $this->db();
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($db);
        \Tests\Support\RuntimeOwedWorkViews::create($db);
        self::assertTrue($db->exec("INSERT INTO connections (id, config_key, name, type, api_key) VALUES (3, 'sonarr_main', 'Sonarr', 'sonarr', 'key')"));
        self::assertTrue($db->exec("INSERT INTO libraries (id, name) VALUES (7, 'Shows')"));
        self::assertTrue($db->exec("INSERT INTO library_paths (library_id, path, media_manager_connection_id) VALUES (7, '/s', 3)"));
        $this->seedTitleChain(10, '/s/Held', '/s/Held/S01E01.mkv');
        $this->seedTitleChain(11, '/s/New', '/s/New/S01E01.mkv');
        $this->seedTitleChain(12, '/s/Owed', '/s/Owed/S01E01.mkv');
        self::assertTrue($db->exec('UPDATE media_files SET library_id = 7'));
        self::assertTrue($db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES (10, 3, 'sonarr', '2026-10-10', '2026-10-10')"));
        self::assertTrue($db->exec("INSERT INTO owed_media_manager_reads (title_path, owed_at, reads) VALUES ('/s/Owed', '2026-11-01 00:00:00', 3)"));
    }

    /**
     * The first fill owes the titles the manager holds no row for, leaves a title already owed
     * with its place and read count, and records the library, so the next scan owes nothing.
     */
    public function testAManagerBoundAfterTheFirstScanOwesItsUnansweredTitlesOnce(): void
    {
        $fills = $this->fills();

        $fills->oweFirstFills(true, ScanFence::everyLibrary());

        self::assertSame([['/s/New', 0], ['/s/Owed', 3]], $this->owed());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills WHERE library_id = 7 AND connection_id = 3'));
        $this->db()->exec("DELETE FROM owed_media_manager_reads WHERE title_path = '/s/New'");
        $fills->oweFirstFills(true, ScanFence::everyLibrary());
        self::assertSame([['/s/Owed', 3]], $this->owed(), 'an asked library owes nothing again');
    }

    /** A dry run writes nothing, neither the debt nor the record. */
    public function testADryRunOwesNothing(): void
    {
        $this->fills()->oweFirstFills(false, ScanFence::everyLibrary());

        self::assertSame([['/s/Owed', 3]], $this->owed());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'));
    }

    /**
     * A manager unbound from the library, or turned off, no longer serves it, so its row is
     * forgotten and binding it again is a first fill again.
     */
    public function testAManagerThatNoLongerServesTheLibraryIsForgotten(): void
    {
        $fills = $this->fills();
        $fills->oweFirstFills(true, ScanFence::everyLibrary());
        self::assertSame([3 => ['key' => 'sonarr_main', 'type' => 'sonarr', 'libraries' => [7 => '']]], $fills->served());

        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        $fills->oweFirstFills(true, ScanFence::everyLibrary());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'));
        self::assertSame([], $fills->served());
    }

    /** A forced pass of a type with no failed title records each library its scope covers whole. */
    public function testACleanForcedPassRecordsTheLibrariesItsScopeCovers(): void
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([7 => ['id' => 7, 'paths' => [['path' => '/s']]]]));
        $fills = $this->fills($libraries);

        $fills->closeReadUnder(['radarr'], ScanFence::everyLibrary());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'), 'no Radarr serves the library');
        $fills->closeReadUnder(['sonarr'], ScanFence::selected(['/s/New']));
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'), 'one title folder does not cover the library');
        $fills->closeReadUnder(['sonarr'], ScanFence::selected(['/s']));
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'));
    }

    /**
     * A scan over one title folder holds only part of the library, so it neither owes the
     * library's first fill nor records it, and the next scan of the whole library still owes it.
     */
    public function testAScanOverSelectedPathsLeavesTheFirstFillOfALibraryItHoldsInPart(): void
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([7 => ['id' => 7, 'paths' => [['path' => '/s']]]]));
        $fills = $this->fills($libraries);

        $fills->oweFirstFills(true, ScanFence::selected(['/s/New']));
        self::assertSame([['/s/Owed', 3]], $this->owed(), 'the scan owes nothing');
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_library_fills'), 'the library is not recorded as asked');

        $fills->oweFirstFills(true, ScanFence::selected(['/s']));
        self::assertSame([['/s/New', 0], ['/s/Owed', 3]], $this->owed(), 'a scan of the whole library owes it');
    }

    private function fills(?LibraryRepository $libraries = null): MediaManagerLibraryFills
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaManagerLibraryFills(
            new MediaManagerLibraryFillRepository($this->mainDatabase(), new SqliteRunnerFactory(), $logger),
            new MediaManagerOwedReadRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory())),
            $libraries ?? self::createStub(LibraryRepository::class),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** @return list<array{string, int}> each owed title folder with its read count */
    private function owed(): array
    {
        $rows = [];
        $result = $this->db()->query('SELECT title_path, reads FROM owed_media_manager_reads ORDER BY title_path');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::string($row['title_path'] ?? null), RowCast::int($row['reads'] ?? null)];
        }

        return $rows;
    }
}
