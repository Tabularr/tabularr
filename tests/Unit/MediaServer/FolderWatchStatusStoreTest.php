<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Config\Model\PathMapper;
use App\Connections\Jellyfin\Probes\JellyfinFamilyConnectionTester;
use App\Connections\Plex\Probes\PlexConnectionTester;
use App\Connections\Plex\Support\PlexFolderWatch;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\FolderWatchStatusStore;
use App\Web\Presenters\HelpIcon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/** Monitoring discoveries cover mapped app libraries and survive in connection properties. */
final class FolderWatchStatusStoreTest extends TestCase
{
    /** @return iterable<string, array{list<bool|null>, FolderWatchStatus}> */
    public static function libraryStates(): iterable
    {
        yield 'all monitored' => [[true, true], FolderWatchStatus::Yes];
        yield 'partly monitored' => [[true, false], FolderWatchStatus::Some];
        yield 'none monitored' => [[false, false], FolderWatchStatus::No];
        yield 'missing flag' => [[true, null], FolderWatchStatus::Unknown];
        yield 'failed request' => [[], FolderWatchStatus::Unknown];
    }

    /** @param list<bool|null> $states */
    #[DataProvider('libraryStates')]
    public function testOnlyOverlappingAssignedLibrariesDetermineMonitoring(array $states, FolderWatchStatus $expected): void
    {
        [$store, $db] = $this->store();
        $libraries = [];
        foreach ($states as $index => $enabled) {
            $libraries[] = ['Locations' => ['/remote/TV/Part' . $index], 'LibraryOptions' => ['EnableRealtimeMonitor' => $enabled]];
        }
        $libraries[] = ['Locations' => ['/remote/Unrelated'], 'LibraryOptions' => ['EnableRealtimeMonitor' => true]];
        $libraries[] = ['Locations' => ['/remote/OtherServer'], 'LibraryOptions' => ['EnableRealtimeMonitor' => true]];
        $libraries[] = ['Locations' => ['/remote/Disabled'], 'LibraryOptions' => ['EnableRealtimeMonitor' => true]];
        $store->recordJellyfin(1, new PathMapper([['remote' => '/remote', 'local' => '/local']]), $libraries);
        self::assertSame($expected, $store->statuses()['server']);
        self::assertSame('identity', $db->querySingle("SELECT json_extract(properties_json, '$.existing') FROM connections WHERE id=1"));
    }

    public function testPlexReadsOnlyTheFilesystemMonitoringPreference(): void
    {
        foreach ([true => FolderWatchStatus::Yes, false => FolderWatchStatus::No] as $enabled => $expected) {
            self::assertSame($expected, PlexFolderWatch::fromSettings([
                ['id' => 'ScheduledLibraryUpdatesEnabled', 'value' => !$enabled],
                ['id' => 'FSEventLibraryPartialScanEnabled', 'value' => !$enabled],
                ['id' => 'FSEventLibraryUpdatesEnabled', 'value' => (bool) $enabled],
            ]));
        }
        self::assertSame(FolderWatchStatus::Unknown, PlexFolderWatch::fromSettings([]));
    }

    public function testPlexTestConnectionStoresPrefsAndFailureBecomesUnknown(): void
    {
        [$store] = $this->store();
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"MediaContainer":{"Directory":[]}}'),
            Fixture::response('{"MediaContainer":{"version":"1.41.6.9685-d301f511a"}}'),
            Fixture::response('{"MediaContainer":{"Setting":[{"id":"FSEventLibraryUpdatesEnabled","value":false}]}}'),
            Fixture::response('', 503),
        ]);
        $tester = new PlexConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger), $store, new ResultHandler($fixture->logger));
        $definition = ['id' => 'server', 'address' => 'host', 'api_key' => 'key'];
        self::assertTrue($tester->test('plex', $definition, [])->isSuccess());
        self::assertSame(FolderWatchStatus::No, $store->statuses()['server']);
        self::assertSame('http://host/:/prefs', $fixture->requests[2][1]);
        self::assertTrue($tester->test('plex', $definition, [])->isFailure());
        self::assertSame(FolderWatchStatus::Unknown, $store->statuses()['server']);
    }

    public function testJellyfinTestConnectionStoresVirtualFolderOptions(): void
    {
        [$store] = $this->store();
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Version":"10.11"}'),
            Fixture::response('[{"Locations":["/remote/TV"],"LibraryOptions":{"EnableRealtimeMonitor":false}}]'),
        ]);
        $tester = new JellyfinFamilyConnectionTester(new ConnectionHttp($fixture->http, $fixture->logger), $store, new ResultHandler($fixture->logger));
        self::assertTrue($tester->test('jellyfin', ['id' => 'server', 'address' => 'host', 'api_key' => 'key',
            'path_mappings' => [['remote' => '/remote', 'local' => '/local']],
        ], [])->isSuccess());
        self::assertSame(FolderWatchStatus::No, $store->statuses()['server']);
        self::assertSame('http://host/Library/VirtualFolders', $fixture->requests[1][1]);
    }

    /** The example of a change from outside Tabularr that a warning names. */
    private const string EXAMPLE = 'such as files that Sonarr imports';

    public function testWarningsOnlyCoverUnmonitoredFoldersWithoutAllChanges(): void
    {
        foreach (ScanRequests::cases() as $choice) {
            foreach (FolderWatchStatus::cases() as $status) {
                self::assertSame($choice !== ScanRequests::All && in_array($status, [FolderWatchStatus::No, FolderWatchStatus::Some], true), $status->warning($choice, self::EXAMPLE) !== '');
            }
        }
        self::assertStringContainsString('some of the folders of its library paths', FolderWatchStatus::Some->warning(ScanRequests::App, self::EXAMPLE));
    }

    /** This app's changes are still asked for, so only changes made elsewhere are missed. */
    public function testEachChoiceNamesTheChangesTheServerMisses(): void
    {
        self::assertStringStartsWith('New and moved files stay unknown', FolderWatchStatus::No->warning(ScanRequests::Off, self::EXAMPLE));
        self::assertStringStartsWith('Files added or moved outside Tabularr, such as files that Sonarr imports, stay unknown', FolderWatchStatus::No->warning(ScanRequests::App, self::EXAMPLE));
        self::assertStringStartsWith('Files added or moved outside Tabularr, such as files that you copy into a library yourself, stay unknown', FolderWatchStatus::No->warning(ScanRequests::App, ScanRequests::importExample(['plex'])));
        self::assertSame([
            'off' => ['no' => FolderWatchStatus::No->warning(ScanRequests::Off, self::EXAMPLE), 'some' => FolderWatchStatus::Some->warning(ScanRequests::Off, self::EXAMPLE)],
            'app' => ['no' => FolderWatchStatus::No->warning(ScanRequests::App, self::EXAMPLE), 'some' => FolderWatchStatus::Some->warning(ScanRequests::App, self::EXAMPLE)],
        ], FolderWatchStatus::warningsByChoice(self::EXAMPLE));
    }

    /** The table shows a short line, and its hover says the same as the dialog's warning. */
    public function testEachTipFitsAHoverAndAppearsExactlyWhereAWarningDoes(): void
    {
        foreach (ScanRequests::cases() as $choice) {
            foreach (FolderWatchStatus::cases() as $status) {
                $tip = $status->tip($choice);
                self::assertSame($status->warning($choice, self::EXAMPLE) !== '', $tip !== '');
                self::assertSame($tip !== '', $status->note($choice) !== '');
                self::assertLessThanOrEqual(HelpIcon::MAX_HOVER_LENGTH, mb_strlen($tip));
            }
        }
        self::assertSame('Misses new and moved files', FolderWatchStatus::No->note(ScanRequests::Off));
        self::assertSame('Misses files from outside Tabularr', FolderWatchStatus::Some->note(ScanRequests::App));
        self::assertSame('This server watches none of its folders, so new and moved files wait for its next scan.', FolderWatchStatus::No->tip(ScanRequests::Off));
        self::assertSame('This server watches only some of its folders, so files from outside Tabularr wait for its next scan.', FolderWatchStatus::Some->tip(ScanRequests::App));
    }

    public function testFailedMonitoringRequestsReplaceAnEarlierDiscoveryWithUnknown(): void
    {
        foreach (['plex', 'jellyfin', 'emby'] as $type) {
            [$store] = $this->store();
            $store->record(1, FolderWatchStatus::No);
            $fixture = new Fixture(self::createStub(HttpClient::class), [
                Fixture::response('{"MediaContainer":{"Directory":[]},"Version":"1"}'),
                Fixture::response('', 503),
            ]);
            $http = new ConnectionHttp($fixture->http, $fixture->logger);
            $handler = new ResultHandler($fixture->logger);
            $tester = $type === 'plex' ? new PlexConnectionTester($http, $store, $handler)
                : new JellyfinFamilyConnectionTester($http, $store, $handler);
            self::assertTrue($tester->test($type, ['id' => 'server', 'address' => 'host', 'api_key' => 'key'], [])->isSuccess());
            self::assertSame(FolderWatchStatus::Unknown, $store->statuses()['server']);
        }
    }

    /**
     * Library paths that cannot be read say nothing about which libraries are the server's, so
     * the status is Unknown, as it is when the server's libraries cannot be read. A status found
     * earlier is never answered as what this check found, and Test Connection answers with it.
     */
    public function testLibraryPathsThatCannotBeReadReplaceAnEarlierDiscoveryWithUnknown(): void
    {
        [$store] = $this->store(pathsRead: false);
        $store->record(1, FolderWatchStatus::No);

        $store->recordJellyfin(1, new PathMapper([['remote' => '/remote', 'local' => '/local']]), [
            ['Locations' => ['/remote/TV'], 'LibraryOptions' => ['EnableRealtimeMonitor' => true]],
        ]);

        self::assertSame(FolderWatchStatus::Unknown, $store->statuses()['server']);
    }

    /** @return array{FolderWatchStatusStore, SqliteConnection} */
    private function store(bool $pathsRead = true): array
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, properties_json TEXT, updated_at TEXT, deleted_at TEXT);
            INSERT INTO connections VALUES (1, 'server', '{\"existing\":\"identity\"}', '', NULL)");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = new SpyLogger();
        $repository = new ConnectionRepository($main, new SqliteRunnerFactory(), $logger, self::createStub(ConnectionTypeChangePurge::class), new \App\Connections\Registry\ConnectionDataClearRepository($main, $logger, new SqliteRunnerFactory()));
        $paths = self::createStub(LibraryPathCache::class);
        $paths->method('getAll')->willReturn($pathsRead ? \App\Core\Models\Result::successWithArray([
            ['id' => 1, 'path' => '/local/TV', 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
            ['id' => 2, 'path' => '/local/OtherServer', 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => [2]],
            ['id' => 3, 'path' => '/local/Disabled', 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => []],
        ]) : \App\Core\Models\Result::databaseFailure('no such table: library_path_media_servers'));
        return [new FolderWatchStatusStore($repository, $paths, new ResultHandler($logger)), $db];
    }
}
