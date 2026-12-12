<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\MediaServerScanCoverage;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A media server type is left out of a scan only when every scanned folder lies over a library
 * path that names a media server, and none of those paths names a connection of the type.
 */
final class MediaServerScanCoverageTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const array PATHS = [
        '/media/Videos' => [1, 2],
        '/media/Music' => [3],
        '/media/Home' => [],
    ];

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex Main', 'plex'), (2, 'jf_main', 'Jellyfin Main', 'jellyfin'), (3, 'plex_music', 'Plex Music', 'plex')");
        $this->logger = new SpyLogger();
    }

    public function testATypeNoFolderNamesIsLeftOutAndLogged(): void
    {
        self::assertSame(['jellyfin'], $this->leftOut(['/media/Music/10cc/Album']));
        self::assertSame(
            ['Jellyfin takes no part in this scan, because no library path over the scanned folders names Jellyfin Main.'],
            $this->infoLines(),
        );
    }

    /** One connection of a type the path names keeps the type, whichever one it is. */
    public function testOneNamedConnectionKeepsItsType(): void
    {
        self::assertSame([], $this->leftOut(['/media/Videos/Movies/A (2020)']));
        self::assertSame([], $this->leftOut(['/media/Music/10cc', '/media/Videos']));
        self::assertSame([], $this->infoLines());
    }

    /** A path that names no server, and a folder no path holds, leave every server in. */
    public function testAFolderNoServerIsNamedForKeepsEveryServer(): void
    {
        self::assertSame([], $this->leftOut(['/media/Home/2020']));
        self::assertSame([], $this->leftOut(['/media/Music/10cc', '/media/Home/2020']));
        self::assertSame([], $this->leftOut(['/media/Music/10cc', '/elsewhere']));
        self::assertSame([], $this->leftOut(['/media']));
    }

    /** A connection with no row yet cannot be ruled out. */
    public function testAConnectionWithNoRowKeepsItsType(): void
    {
        $this->db()->exec("DELETE FROM connections WHERE config_key = 'jf_main'");

        self::assertSame([], $this->leftOut(['/media/Music/10cc']));
    }

    public function testNoFolderOrNoTypeLeavesNothingOut(): void
    {
        self::assertSame([], $this->leftOut([]));
        self::assertSame([], $this->coverage()->typesLeftOut([], ['/media/Music']));
    }

    /**
     * A scan asks a connection when a library path over its folders names it, so a scan of the
     * music folder asks Plex Music and not Plex Main, and a folder no server is named for asks
     * every connection.
     */
    public function testAScanAsksTheConnectionsItsFoldersName(): void
    {
        $coverage = $this->coverage();
        $main = self::connection('plex_main', 'Plex Main', 'plex');
        $music = self::connection('plex_music', 'Plex Music', 'plex');

        self::assertSame([false, true], [$coverage->serves($main, ['/media/Music/10cc']), $coverage->serves($music, ['/media/Music/10cc'])]);
        self::assertSame([true, false], [$coverage->serves($main, ['/media/Videos/Movies']), $coverage->serves($music, ['/media/Videos/Movies'])]);
        self::assertSame([true, true], [$coverage->serves($main, ['/media/Home/2020']), $coverage->serves($music, [])]);
    }

    /**
     * @param list<string> $folders
     * @return list<string>
     */
    private function leftOut(array $folders): array
    {
        return $this->coverage()->typesLeftOut(['plex', 'jellyfin'], $folders);
    }

    private function coverage(): MediaServerScanCoverage
    {
        $connections = [
            'plex'     => [self::connection('plex_main', 'Plex Main', 'plex'), self::connection('plex_music', 'Plex Music', 'plex')],
            'jellyfin' => [self::connection('jf_main', 'Jellyfin Main', 'jellyfin')],
        ];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(static fn(?string $type = null): array => $connections[$type ?? ''] ?? []);
        $paths = self::createStub(LibraryPathCache::class);
        $rows = [];
        foreach (self::PATHS as $path => $allowed) {
            $rows[] = ['path' => $path, 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => $allowed];
        }
        $paths->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray($rows));
        $main = $this->mainDatabase();
        $runners = new SqliteRunnerFactory();

        return new MediaServerScanCoverage(
            $registry,
            new ConnectionRepository(
                $main,
                $runners,
                $this->logger,
                new MediaServerSweepRepository($main, $runners, $this->logger),
                new \App\Connections\Registry\ConnectionDataClearRepository($main, $this->logger, $runners),
            ),
            $paths,
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    private static function connection(string $id, string $name, string $type): Connection
    {
        return new Connection($id, $name, $type, true, 'server.lab', 1, false, '', 'key', '');
    }

    /** @return list<string> */
    private function infoLines(): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            if ($entry['level'] === LogLevel::Info && is_string($entry['message'])) {
                $lines[] = $entry['message'];
            }
        }

        return $lines;
    }
}
