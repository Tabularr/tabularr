<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Services;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyFolderReadWait;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\ServerFolderReadWait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/**
 * Jellyfin and Emby each wait their library monitor delay before they read a folder a library scan
 * names. The connection monitor reads the setting from the server's
 * `/System/Configuration` once an hour at most and keeps it with the connection.
 */
#[CoversClass(JellyfinFamilyFolderReadWait::class)]
#[CoversClass(ServerFolderReadWait::class)]
final class JellyfinFamilyFolderReadWaitTest extends LibraryMutationDatabaseTest
{
    private SettableMonotonicClock $clock;

    /** @var list<string> the addresses asked */
    private array $asked = [];

    private int $delay = 60;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SettableMonotonicClock();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'jf', 'Jellyfin', 'jellyfin'), (2, 'emby', 'Emby', 'emby'), (3, 'plex', 'Plex', 'plex')");
    }

    /** @return iterable<string, array{string, string, int, int}> */
    public static function servers(): iterable
    {
        yield 'Jellyfin at its default' => ['jf', 'jellyfin', 60, 60];
        yield 'Jellyfin at a longer delay' => ['jf', 'jellyfin', 300, 300];
        yield 'Emby at its default' => ['emby', 'emby', 90, 90];
        yield 'Emby at a longer delay' => ['emby', 'emby', 300, 300];
    }

    #[DataProvider('servers')]
    public function testTheServersWaitIsKeptAndReadAfterItsRequestsWithAMargin(string $key, string $type, int $delay, int $wait): void
    {
        $this->delay = $delay;

        $this->observer()->observe(self::connection($key, $type), '10.11.11');

        self::assertSame(['http://server.lab:8096'], $this->asked);
        self::assertSame($wait + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $this->waits()->after($key, 60));
        self::assertSame(600, $this->waits()->after($key, 600), 'A fixed wait that is longer stays.');
    }

    public function testItAsksAgainOnlyOnceAnHourHasPassed(): void
    {
        $observer = $this->observer();
        $observer->observe(self::connection('jf', 'jellyfin'), '10.11.11');
        $this->clock->advance(SettingsRegistry::MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS - 1);
        $observer->observe(self::connection('jf', 'jellyfin'), '10.11.11');
        self::assertCount(1, $this->asked);

        $this->clock->advance(1);
        $this->delay = 120;
        $observer->observe(self::connection('jf', 'jellyfin'), '10.11.11');

        self::assertCount(2, $this->asked);
        self::assertSame(120 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $this->waits()->after('jf', 60));
    }

    public function testPlexIsNotAskedAndAServerNotAskedYetKeepsTheFixedWait(): void
    {
        $this->observer()->observe(self::connection('plex', 'plex'), '1.43.6');

        self::assertSame([], $this->asked);
        self::assertSame(60, $this->waits()->after('plex', 60));
        self::assertSame(60, $this->waits()->after('jf', 60));
    }

    public function testAServerThatDoesNotAnswerKeepsWhatWasKept(): void
    {
        $observer = $this->observer();
        $observer->observe(self::connection('jf', 'jellyfin'), '10.11.11');
        $this->delay = -1;
        $this->clock->advance(SettingsRegistry::MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS);

        $observer->observe(self::connection('jf', 'jellyfin'), '10.11.11');

        self::assertSame(60 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $this->waits()->after('jf', 60));
    }

    private function observer(): JellyfinFamilyFolderReadWait
    {
        $client = self::createStub(JellyfinFamilyApiClient::class);
        $client->method('getLibraryMonitorDelay')->willReturnCallback(function (string $baseUrl): Result {
            $this->asked[] = $baseUrl;

            return $this->delay < 0 ? Result::dependencyFailure('no answer') : Result::successWithInt($this->delay);
        });

        return new JellyfinFamilyFolderReadWait(
            $client,
            StubConnectionRegistry::of([self::connection('jf', 'jellyfin'), self::connection('emby', 'emby')]),
            $this->repository(),
            $this->clock,
            new ResultHandler($this->logger),
        );
    }

    private function waits(): ServerFolderReadWait
    {
        return new ServerFolderReadWait($this->repository(), new ResultHandler($this->logger));
    }

    private function repository(): ConnectionRepository
    {
        return new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));
    }

    private static function connection(string $key, string $type): Connection
    {
        return new Connection($key, ucfirst($type), $type, true, 'server.lab', 8096, false, '', 'key', '');
    }
}
