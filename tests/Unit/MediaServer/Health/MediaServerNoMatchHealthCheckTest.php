<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Health;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\LibraryPathCache;
use App\MediaServer\Health\MediaServerNoMatchHealthCheck;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The warning for a media server whose last full sync matched no file, over a migrated
 * database with the runtime schema attached.
 *
 * It fires for a recorded miss, and stays quiet once the record is cleared, for a server
 * bound to no library path, for a disabled one, and for a record that is not a media server.
 */
final class MediaServerNoMatchHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    use CreatesTemporaryDirectories;

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();
        $dir = $this->createTemporaryDirectory('msnomatch');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug));
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->mainDatabase, $logger, new RuntimeDatabase($logger, $dir), $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $this->seedConnection(10, 'plex_main', 'Plex Main', 'plex');
        $this->seedConnection(11, 'emby_main', 'Emby', 'emby');
        $this->seedConnection(12, 'sonarr_main', 'Sonarr Main', 'sonarr');
    }

    public function testWarnsAboutAServerWhoseLastSyncMatchedNothing(): void
    {
        $this->recordMiss('plex_main');

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame(MediaServerNoMatchHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Plex Main matched no files', $issues[0]->title);
        self::assertStringStartsWith('Plex Main lists its libraries, but none of its files matched', $issues[0]->message);
        self::assertStringContainsString('path mappings', $issues[0]->message);
        self::assertStringContainsString('edit each of those library paths on the ' . NameMark::of(SettingsPath::Libraries->value) . NameMark::fromStars(' page and uncheck the server under *Media Servers*.'), $issues[0]->message);
        self::assertSame('/settings/connections', $issues[0]->actionUrl);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('plex_main', $issues[0]->fingerprint);
    }

    public function testNamesEveryAffectedServerInOneIssue(): void
    {
        $this->recordMiss('plex_main');
        $this->recordMiss('emby_main');

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 media servers matched no files', $issues[0]->title);
        self::assertStringStartsWith('Emby and Plex Main list their libraries, but none of their files', $issues[0]->message);
        self::assertSame('emby_main,plex_main', $issues[0]->fingerprint);
    }

    public function testQuietOnceTheRecordIsCleared(): void
    {
        $this->recordMiss('plex_main');
        self::assertTrue($this->misses()->clear('plex_main')->isSuccess());

        self::assertSame([], $this->check()->issues());
    }

    public function testQuietForAServerBoundToNoLibraryPath(): void
    {
        $this->recordMiss('plex_main');

        self::assertSame([], $this->check(servedBy: [])->issues());
    }

    public function testQuietForADisabledServer(): void
    {
        $this->recordMiss('plex_main');

        self::assertSame([], $this->check(plexEnabled: false)->issues());
    }

    public function testIgnoresARecordForAConnectionThatIsNotAMediaServer(): void
    {
        $this->recordMiss('sonarr_main');

        self::assertSame([], $this->check()->issues());
    }

    /** An unrelated connection cannot prevent a later recorded miss from reaching the health report. */
    public function testAnUnrecordedConnectionDoesNotHideALaterRecordedMiss(): void
    {
        $this->recordMiss('emby_main');
        $issues = $this->check()->issues();
        self::assertCount(1, $issues);
        self::assertSame('emby_main', $issues[0]->fingerprint);
        self::assertSame('Emby matched no files', $issues[0]->title);
    }

    /** A record of the syncs that cannot be read gives the muted row, because a server may have matched nothing. */
    public function testAnUnreadableRecordSaysTheSyncsWereNotChecked(): void
    {
        $this->db()->exec('DROP TABLE "runtime"."mediaserver_unmatched_syncs"');

        self::assertNotChecked($this->check()->issues(), MediaServerNoMatchHealthCheck::KEY);
    }

    /** A connection whose ID cannot be read is a server nobody checked, so the muted row stands beside nothing else. */
    public function testAConnectionThatCannotBeReadSaysTheSyncsWereNotChecked(): void
    {
        $this->recordMiss('plex_main');
        $this->db()->exec('DROP TABLE connections');

        self::assertNotChecked($this->check()->issues(), MediaServerNoMatchHealthCheck::KEY);
    }

    /**
     * Library paths that cannot be read are not library paths that name no server, so a
     * recorded miss gives the muted row rather than a green check.
     */
    public function testLibraryPathsThatCannotBeReadSayTheSyncsWereNotChecked(): void
    {
        $this->recordMiss('plex_main');

        self::assertNotChecked($this->check(pathsRead: false)->issues(), MediaServerNoMatchHealthCheck::KEY);
    }

    /** @param list<int> $servedBy the connection row ids the one library path names */
    private function check(array $servedBy = [10, 11], bool $plexEnabled = true, bool $pathsRead = true): MediaServerNoMatchHealthCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn(array_values(array_filter([
            $plexEnabled ? $this->connection('plex_main', 'Plex Main', 'plex') : null,
            $this->connection('emby_main', 'Emby', 'emby'),
            $this->connection('sonarr_main', 'Sonarr Main', 'sonarr'),
        ])));

        $paths = self::createStub(LibraryPathCache::class);
        $paths->method('getAll')->willReturn($pathsRead ? Result::successWithArray([
            ['path' => '/media/movies', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => $servedBy],
        ]) : Result::databaseFailure('no such table: library_path_media_servers'));

        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = $this->mainDatabase();

        return new MediaServerNoMatchHealthCheck(
            $registry,
            new ConnectionRepository($mainDatabase, new SqliteRunnerFactory(), $logger, new MediaServerSweepRepository($mainDatabase, new SqliteRunnerFactory(), $logger), new \App\Connections\Registry\ConnectionDataClearRepository($mainDatabase, $logger, new SqliteRunnerFactory())),
            $this->misses(),
            $paths,
            new ResultHandler($logger),
        );
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
        parent::tearDown();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->mainDatabase);

        return $this->mainDatabase;
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function recordMiss(string $connectionKey): void
    {
        self::assertTrue($this->misses()->recordMiss($connectionKey, '2026-10-07 10:00:00')->isSuccess());
    }

    private function misses(): MediaServerUnmatchedSyncRepository
    {
        return new MediaServerUnmatchedSyncRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function connection(string $id, string $name, string $type): Connection
    {
        return new Connection($id, $name, $type, true, 'localhost', 32400, false, '', 'key', '');
    }

    private function seedConnection(int $id, string $configKey, string $name, string $type): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, created_at)
                           VALUES ({$id}, '{$configKey}', '{$name}', '{$type}', 1, 'localhost', 32400, 0, '', '', '', '2026-07-10 00:00:00')");
    }
}
