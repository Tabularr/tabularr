<?php

declare(strict_types=1);

namespace Tests\Unit\Library\OwedRefreshes;

use App\Connections\Registry\Connection;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\ConnectionVersionRepository;
use App\Library\OwedRefreshes\ServiceVersionRefreshes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A version refresh is owed once per connection, by the libraries it serves, the first time
 * the monitor sees the service at the version, whether the service or the app upgraded last.
 *
 * It runs against the real `notices` and `connection_versions` tables, with the installed
 * Sonarr declaration of Sonarr 5.
 */
final class ServiceVersionRefreshesTest extends TestCase
{
    private const string KEY = 'sonarr_5_series_details';

    private SqliteConnection $db;

    /** @var list<array{EventType, string}> */
    private array $events = [];

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(CurrentSchema::noticesDdl());
        $this->db->exec(CurrentSchema::connectionVersionsDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAConnectionFromBeforeTheTableOwesTheRefreshWhenItsServiceAlreadyMeetsTheVersion(): void
    {
        $this->seed('sonarr_main', '', []);

        $this->observer()->observe(self::sonarr(), '5.0.0.2742');

        self::assertSame('[1,4]', $this->owedPayload());
        self::assertSame(['5.0.0.2742', '["sonarr_5_series_details"]'], $this->row('sonarr_main'));
        self::assertSame([], $this->events);
    }

    public function testASonarrUpgradeFromFourToFiveRecordsTheChangeAndOwesTheRefreshOnce(): void
    {
        $this->seed('sonarr_main', '4.0.20.3012', []);
        $observer = $this->observer();

        $observer->observe(self::sonarr(), '4.0.20.3012');
        self::assertNull($this->owedPayload());
        self::assertSame([], $this->events);

        $observer->observe(self::sonarr(), '5.0.0.2742');
        self::assertSame('[1,4]', $this->owedPayload());
        self::assertSame([[EventType::ConnectionVersionChanged, 'Sonarr (sonarr_main) now reports version 5.0.0.2742, up from 4.0.20.3012.']], $this->events);

        $this->db->exec("DELETE FROM notices WHERE notice_key = 'refresh.sonarr_5_series_details'");
        $observer->observe(self::sonarr(), '5.0.1.2800');
        self::assertNull($this->owedPayload(), 'A settled refresh is never owed again by the same connection.');
    }

    public function testAConnectionAddedAfterTheTableRaisesNothingAndRemembersWhatItMet(): void
    {
        $this->observer()->observe(self::sonarr(), '5.0.0.2742');

        self::assertNull($this->owedPayload());
        self::assertSame(['5.0.0.2742', '["sonarr_5_series_details"]'], $this->row('sonarr_main'));
    }

    public function testASecondConnectionAddsItsLibrariesToAnOpenRowAndADismissedRowStaysDismissed(): void
    {
        $this->seed('sonarr_main', '', []);
        $this->seed('sonarr_anime', '', []);
        $observer = $this->observer();
        $this->notices()->raise(NoticeKind::Refresh, self::KEY, '[9]')->getValue();

        $observer->observe(self::sonarr(), '5.0.0.2742');
        self::assertSame('[1,4,9]', $this->owedPayload());

        $this->notices()->dismiss(NoticeKind::Refresh, self::KEY)->getValue();
        $observer->observe(self::sonarr('sonarr_anime'), '5.0.0.2742');
        self::assertSame('[1,4,9]', $this->owedPayload());
        self::assertNotNull($this->db->querySingle("SELECT dismissed_at FROM notices WHERE notice_key = 'refresh.sonarr_5_series_details'"));
        self::assertSame(['5.0.0.2742', '["sonarr_5_series_details"]'], $this->row('sonarr_anime'));
        self::assertContains(
            'Sonarr (sonarr_anime) reached version 5.0 for the refresh sonarr_5_series_details, which the user dismissed before.',
            array_map(static fn(array $entry): string => implode(' ', (array) $entry['message']), $this->logger->entries),
        );
    }

    public function testAnOpenRowWithAPayloadThatIsNotJsonIsWarnedAboutAndReplaced(): void
    {
        $this->seed('sonarr_main', '', []);
        $observer = $this->observer();
        $this->notices()->raise(NoticeKind::Refresh, self::KEY, '{broken')->getValue();

        $observer->observe(self::sonarr(), '5.0.0.2742');

        self::assertSame('[1,4]', $this->owedPayload());
        $warnings = array_values(array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('notices.payload_json of row refresh.sonarr_5_series_details is not valid JSON', implode(' ', (array) $warnings[0]['message']));
    }

    public function testAnUnchangedVersionWritesNothing(): void
    {
        $this->seed('sonarr_main', '5.0.0.2742', [self::KEY]);
        $this->db->exec("UPDATE connection_versions SET seen_at = 'then'");

        $this->observer()->observe(self::sonarr(), '5.0.0.2742');

        self::assertSame('then', $this->db->querySingle('SELECT seen_at FROM connection_versions'));
    }

    public function testATypeWithNoDeclarationStillRecordsItsVersionChange(): void
    {
        $this->seed('radarr_main', '5.28.0', []);

        $this->observer()->observe(new Connection('radarr_main', 'Main', 'radarr', true, 'host', 7878, false, '', 'key', ''), '6.0.4');

        self::assertSame(['6.0.4', '[]'], $this->row('radarr_main'));
        self::assertSame([[EventType::ConnectionVersionChanged, 'Radarr (radarr_main) now reports version 6.0.4, up from 5.28.0.']], $this->events);
    }

    private function observer(): ServiceVersionRefreshes
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            // A series library this Sonarr manages.
            ['id' => 1, 'name' => 'TV', 'paths' => [['path' => '/tv', 'media_type' => 'series', 'connection_config_key' => 'sonarr_main', 'media_servers' => []]]],
            // A movie library is not a series library, whoever manages it.
            ['id' => 2, 'name' => 'Movies', 'paths' => [['path' => '/movies', 'media_type' => 'movie', 'connection_config_key' => 'sonarr_main', 'media_servers' => []]]],
            // A series library another Sonarr manages.
            ['id' => 3, 'name' => 'Anime', 'paths' => [['path' => '/anime', 'media_type' => 'series', 'connection_config_key' => 'sonarr_anime', 'media_servers' => []]]],
            // A library whose second path is this Sonarr's.
            ['id' => 4, 'name' => 'Kids', 'paths' => [
                ['path' => '/kids/a', 'media_type' => 'series', 'connection_config_key' => null, 'media_servers' => ['plex_main']],
                ['path' => '/kids/b', 'media_type' => 'series', 'connection_config_key' => 'sonarr_main', 'media_servers' => []],
            ]],
        ]));
        $recorder = self::createStub(EventRecorder::class);
        $recorder->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = [$type, $message];
        });
        $this->logger = new SpyLogger();

        return new ServiceVersionRefreshes(
            new ConnectionVersionRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            $this->notices(),
            $libraries,
            $recorder,
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    private function notices(): NoticeRepository
    {
        return new NoticeRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function mainDatabase(): MainDatabase
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return $main;
    }

    /** @param list<string> $met */
    private function seed(string $key, string $version, array $met): void
    {
        $statement = $this->db->prepare("INSERT INTO connection_versions (connection_config_key, version, met_refreshes_json, seen_at) VALUES (:key, :version, :met, 'now')");
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':version', $version, SQLITE3_TEXT);
        $statement->bindValue(':met', (string) json_encode($met), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    /** @phpstan-impure */
    private function owedPayload(): ?string
    {
        $payload = $this->db->querySingle("SELECT payload_json FROM notices WHERE notice_key = 'refresh.sonarr_5_series_details'");

        return is_string($payload) ? $payload : null;
    }

    /** @return array{mixed, mixed} */
    private function row(string $key): array
    {
        $row = $this->db->querySingle("SELECT version, met_refreshes_json FROM connection_versions WHERE connection_config_key = '" . $key . "'", true);
        self::assertIsArray($row);

        return [$row['version'], $row['met_refreshes_json']];
    }

    private static function sonarr(string $id = 'sonarr_main'): Connection
    {
        return new Connection($id, 'Main', 'sonarr', true, 'host', 8989, false, '', 'key', '');
    }
}
