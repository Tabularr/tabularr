<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrMonitorClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Connections\Servarr\Updates\ServarrTrashUnmonitorProcessor;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaManager\MediaManagerTrashUnmonitors;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Models\TrashUnmonitorPlan;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\TrashUnmonitorRepository;
use App\MediaManager\TrashUnmonitorCoordinator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * What a trash unmonitors in Sonarr, Radarr and Lidarr, what it refuses, and what a restore
 * monitors again, over a real `media_file_unmonitored_items` table and a doubled API.
 */
final class ServarrTrashUnmonitorProcessorTest extends TestCase
{
    private const string NOW = '2026-10-04 00:00:00';

    private SqliteConnection $db;
    private MainDatabase&Stub $mainDatabase;
    private string $service = 'sonarr';
    private \App\Connections\Registry\ScanRequests $scanRequests = \App\Connections\Registry\ScanRequests::All;
    private int $titleId = 7;
    private int $contextConnectionId = 1;
    private int $satelliteConnectionId = 1;
    private bool $connectionAvailable = true;
    private bool $connectionEnabled = true;

    /** @var list<array{target: MonitorTarget, ids: list<int>, monitored: bool}> */
    private array $writes = [];
    /** @var Result<null>|null */
    private ?Result $writeAnswer = null;

    /** @var array<string, Result<mixed>> */
    private array $reads = [];

    /** @var array<int, Result<string>> the folder the app holds an item at, by item id, where it is not the show's */
    private array $folders = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $this->mainDatabase = self::createStub(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->db);
        $this->mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema(
            $this->mainDatabase,
            new SchemaDdlOperations($this->mainDatabase, self::createStub(LoggerInterface::class)),
        ))->create();

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
            VALUES (1, 'arr_main', 'Main', 'sonarr', 1, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (10, '/tv/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 1, 1, '{$now}'),
            (11, '/tv/Show/S01E02-E03.mkv', 'S01E02-E03.mkv', 'mkv', 1, 1, '{$now}'),
            (12, '/tv/Show/extra.mkv', 'extra.mkv', 'mkv', 1, 1, '{$now}')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Planning refuses a row from another connection before any remote read. */
    public function testPlanningRefusesAnotherConnectionsTitle(): void
    {
        $this->satelliteConnectionId = 2;
        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        self::assertSame([0], array_keys($plan->refusals));
        self::assertStringContainsString('different connection', $plan->refusals[0]);
        self::assertSame([], $this->writes);
    }

    /** A rebind between planning and applying cannot send the old instance's episode ids. */
    public function testApplyingRefusesAConnectionChangedAfterPlanning(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        $this->contextConnectionId = 2;
        self::assertTrue($processor->apply($plan)->isFailure());
        self::assertSame([], $this->writes);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    // Sonarr

    /**
     * Each tracked file unmonitors exactly its own monitored episodes. An episode Sonarr
     * already leaves unmonitored is not named, and a file Sonarr does not track needs nothing.
     */
    public function testSonarrUnmonitorsTheMonitoredEpisodesOfEachTrackedFile(): void
    {
        $this->sonarrSeries();

        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv', 11 => 'S01E02-E03.mkv', 12 => 'extra.mkv']));

        self::assertSame(MonitorTarget::Episode, $plan->target);
        self::assertSame([58, 59], $plan->unmonitor);
        self::assertSame([0 => [58], 1 => [59]], $plan->itemsByKey);
        self::assertSame([], $plan->refusals);
    }

    /** Applying switches the episodes off in one request and records each file's own. */
    public function testApplyingUnmonitorsAndRecordsAndARestoreMonitorsTheFileItemsAgain(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv', 11 => 'S01E02-E03.mkv']));

        self::assertTrue($processor->apply($plan)->isSuccess());
        self::assertSame([['target' => MonitorTarget::Episode, 'ids' => [58, 59], 'monitored' => false]], $this->writes);
        self::assertSame('10:58,11:59', $this->db->querySingle(
            "SELECT group_concat(media_file_id || ':' || remote_id) FROM (SELECT * FROM media_file_unmonitored_items ORDER BY 1, 4)",
        ));

        $this->writes = [];
        self::assertTrue($processor->afterRestore(10, '/tv/Show/restored.mkv')->isSuccess());
        self::assertSame([['target' => MonitorTarget::Episode, 'ids' => [58], 'monitored' => true]], $this->writes);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** A connection switched to Off receives no monitor request when its file returns. */
    public function testARestoreWithScanRequestsOffForgetsTheRecordAndSendsNothing(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        self::assertTrue($processor->apply($processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv'])))->isSuccess());
        $this->writes = [];

        $this->scanRequests = ScanRequests::Off;
        self::assertTrue($processor->afterRestore(10, '/tv/Show/restored.mkv')->isSuccess());
        self::assertSame([], $this->writes);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /**
     * A Sonarr whose database was restored or rebuilt gives its ids to other episodes, and a file
     * can wait in the trash for weeks. A restore monitors again only an id whose series still
     * holds the restored file's folder, so it never switches on an episode of another series.
     */
    public function testARestoreLeavesAnIdThatNowNamesAnotherSeriesUnmonitored(): void
    {
        $records = new TrashUnmonitorRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertTrue($records->record(10, 1, MonitorTarget::Episode, [58, 59])->isSuccess());
        $this->folders[59] = Result::successWithString('/tv/Another Show');

        $restored = $this->processor()->afterRestore(10, '/tv/Show/S01E01.mkv');

        self::assertTrue($restored->isSuccess());
        self::assertSame([['target' => MonitorTarget::Episode, 'ids' => [58], 'monitored' => true]], $this->writes);
        self::assertStringContainsString('Main holds episode 59 in "/tv/Another Show" now, which is not the folder of the restored file, so it stays unmonitored.', $restored->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** An id the app does not answer for, or no longer holds, is not monitored again either. */
    public function testARestoreLeavesAnIdItCannotReadUnmonitored(): void
    {
        $records = new TrashUnmonitorRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertTrue($records->record(10, 1, MonitorTarget::Episode, [58, 59])->isSuccess());
        $this->folders[58] = Result::dependencyFailure('Sonarr did not answer with episode 58.');
        $this->folders[59] = Result::dependencyFailure('Sonarr did not answer with episode 59.');

        $restored = $this->processor()->afterRestore(10, '/tv/Show/S01E01.mkv');

        self::assertTrue($restored->isSuccess());
        self::assertSame([], $this->writes);
        self::assertStringContainsString('Sonarr did not answer with episode 58. It stays unmonitored.', $restored->getValue());
    }

    /** A file that stayed in place in the run that unmonitored it has its items monitored again unread, because that run read them a moment ago. */
    public function testAFileThatStayedInPlaceIsMonitoredAgainWithoutARead(): void
    {
        $records = new TrashUnmonitorRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertTrue($records->record(10, 1, MonitorTarget::Episode, [58])->isSuccess());
        $this->folders[58] = Result::dependencyFailure('Sonarr did not answer with episode 58.');

        self::assertTrue($this->processor()->afterRestore(10, null)->isSuccess());
        self::assertSame([['target' => MonitorTarget::Episode, 'ids' => [58], 'monitored' => true]], $this->writes);
    }

    /** @return iterable<string, array{string, MonitorTarget, ScanRequests}> */
    public static function restoreChoices(): iterable
    {
        foreach (['sonarr' => MonitorTarget::Episode, 'radarr' => MonitorTarget::Movie, 'lidarr' => MonitorTarget::Album] as $type => $target) {
            foreach (ScanRequests::cases() as $choice) {
                yield $type . '/' . $choice->value => [$type, $target, $choice];
            }
        }
    }

    /** A restore monitors only recorded items through App and All, including each manager type. */
    #[DataProvider('restoreChoices')]
    public function testRestoreMonitoringFollowsRecordedItemsAndConnectionChoice(string $type, MonitorTarget $target, ScanRequests $choice): void
    {
        $this->service = $type;
        $this->scanRequests = $choice;
        $records = new TrashUnmonitorRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertTrue($records->record(10, 1, $target, [77])->isSuccess());

        self::assertTrue($this->processor()->afterRestore(10, '/tv/Show/restored.mkv')->isSuccess());
        self::assertSame($choice->includesAppChanges() ? [['target' => $target, 'ids' => [77], 'monitored' => true]] : [], $this->writes);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** Restoring a file trashed without unmonitoring leaves its episodes and other files' records alone. */
    public function testRestoreWithoutUnmonitoringSendsNoMonitorWrite(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        self::assertTrue($processor->apply($processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv'])))->isSuccess());
        $this->writes = [];

        $restored = $processor->afterRestore(11, '/tv/Show/restored.mkv');

        self::assertTrue($restored->isNoOp());
        self::assertFalse($restored->isDryRunNoOp());
        self::assertSame([], $this->writes);
        self::assertSame('10:58', $this->db->querySingle("SELECT media_file_id || ':' || remote_id FROM media_file_unmonitored_items"));
    }

    /** A failed unmonitor records nothing and reports the failure for the caller to refuse. */
    public function testAFailedUnmonitorRecordsNothing(): void
    {
        $this->sonarrSeries();
        $this->writeAnswer = Result::commandFailure('PUT /episode/monitor failed: HTTP 500');
        $processor = $this->processor();

        $applied = $processor->apply($processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv'])));

        self::assertTrue($applied->isFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    /** @return iterable<string, array{\App\Connections\Registry\ScanRequests, bool}> */
    public static function scanChoices(): iterable
    {
        foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
            yield $choice->value => [$choice, $choice !== \App\Connections\Registry\ScanRequests::Off];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scanChoices')]
    public function testTrashUnmonitorFollowsTheConnectionChoice(\App\Connections\Registry\ScanRequests $choice, bool $expected): void
    {
        $this->sonarrSeries();
        $this->scanRequests = $choice;
        $processor = $this->processor();
        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        if (!$expected) {
            self::assertSame([0], array_keys($plan->refusals));
            self::assertSame([], $this->writes);
            return;
        }
        self::assertTrue($processor->apply($plan)->isSuccess());
        self::assertSame([['target' => MonitorTarget::Episode, 'ids' => [58], 'monitored' => false]], $this->writes);
    }

    // Refusals

    public function testAConnectionWithoutFileChangeUpdatesRefusesEveryFile(): void
    {
        $this->sonarrSeries();
        $this->scanRequests = \App\Connections\Registry\ScanRequests::Off;

        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv', 11 => 'S01E02-E03.mkv']));

        self::assertSame([0, 1], array_keys($plan->refusals));
        self::assertStringContainsString('Scan Requests', $plan->refusals[0]);
        self::assertSame([], $plan->unmonitor);
    }

    public function testATitleTheLastSyncDidNotFindRefusesEveryFile(): void
    {
        $this->sonarrSeries();
        $this->titleId = 0;

        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));

        self::assertStringContainsString(NameMark::fromStars('Run *Scan & Update*'), $plan->refusals[0]);
    }

    public function testAReadThatFailedRefusesEveryFile(): void
    {
        $this->sonarrSeries();
        $this->reads['episodes'] = Result::dependencyFailure('Sonarr did not answer with the episodes of series 7.');

        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));

        self::assertSame(['Sonarr did not answer with the episodes of series 7.'], array_values($plan->refusals));
    }

    // Radarr

    public function testRadarrUnmonitorsTheMovieOnlyWhenItsTrackedFileIsTrashed(): void
    {
        $this->service = 'radarr';
        $this->reads['movie'] = Result::successWithArray(['monitored' => true, 'fileId' => 4, 'filePath' => '/tv/Show/S01E01.mkv']);

        $tracked = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        $extra = $this->processor()->plan('/tv/Show', $this->files([12 => 'extra.mkv']));

        self::assertSame([7], $tracked->unmonitor);
        self::assertSame([], $extra->unmonitor);
        self::assertSame([], $extra->refusals);
    }

    // Lidarr

    /** A partial album refuses the files Lidarr tracks, because the album would come back. */
    public function testLidarrRefusesPartOfAnAlbum(): void
    {
        $this->service = 'lidarr';
        $this->reads['albumTrackFiles'] = Result::successWithArray([
            ['id' => 1, 'path' => '/tv/Show/S01E01.mkv'],
            ['id' => 2, 'path' => '/tv/Show/S01E02-E03.mkv'],
        ]);

        $plan = $this->processor()->plan('/tv/Show', $this->files([10 => 'S01E01.mkv', 12 => 'extra.mkv']));

        self::assertSame([0], array_keys($plan->refusals));
        self::assertStringContainsString('1 track of this album is not in this trash', $plan->refusals[0]);
        self::assertSame([], $plan->unmonitor);
    }

    /** A whole album is unmonitored, and monitored again only when its last file is restored. */
    public function testLidarrMonitorsAnAlbumAgainOnlyWhenItsLastFileIsRestored(): void
    {
        $this->service = 'lidarr';
        $this->reads['albumTrackFiles'] = Result::successWithArray([
            ['id' => 1, 'path' => '/tv/Show/S01E01.mkv'],
            ['id' => 2, 'path' => '/tv/Show/S01E02-E03.mkv'],
        ]);
        $this->reads['albumMonitored'] = Result::successWithBool(true);
        $processor = $this->processor();

        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv', 11 => 'S01E02-E03.mkv']));
        self::assertSame([7], $plan->unmonitor);
        self::assertTrue($processor->apply($plan)->isSuccess());
        $this->writes = [];

        self::assertTrue($processor->afterRestore(10, '/tv/Show/restored.mkv')->isNoOp());
        self::assertSame([], $this->writes, 'Another track of the album is still trashed.');

        self::assertTrue($processor->afterRestore(11, '/tv/Show/restored.mkv')->isSuccess());
        self::assertSame([['target' => MonitorTarget::Album, 'ids' => [7], 'monitored' => true]], $this->writes);
    }

    // Fixtures

    /** A series whose two files hold four episodes, one of them already unmonitored, plus one with no file. */
    private function sonarrSeries(): void
    {
        $this->reads['episodeFiles'] = Result::successWithArray([
            ['id' => 1, 'path' => '/tv/Show/S01E01.mkv'],
            ['id' => 2, 'path' => '/tv/Show/S01E02-E03.mkv'],
        ]);
        $this->reads['episodes'] = Result::successWithArray([
            ['id' => 58, 'episodeFileId' => 1, 'monitored' => true],
            ['id' => 59, 'episodeFileId' => 2, 'monitored' => true],
            ['id' => 60, 'episodeFileId' => 2, 'monitored' => false],
            ['id' => 61, 'episodeFileId' => 0, 'monitored' => true],
        ]);
    }

    /**
     * @param array<int, string> $byMediaFileId
     * @return array<int, array{mediaFileId: int, path: string}>
     */
    private function files(array $byMediaFileId): array
    {
        $files = [];
        foreach ($byMediaFileId as $mediaFileId => $name) {
            $files[] = ['mediaFileId' => $mediaFileId, 'path' => '/tv/Show/' . $name];
        }

        return $files;
    }

    private function processor(?ConnectionHttpFixture $httpFixture = null): TrashUnmonitorCoordinator
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $meta = ServarrTypeMeta::forType($this->service);
        self::assertNotNull($meta);

        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(
            fn(string $titlePath): ?ServarrContext => $this->connectionAvailable ? new ServarrContext($meta, $titlePath, 'http://arr', 'key', $this->contextConnectionId, 'Main', [], $this->scanRequests) : null,
        );

        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturnCallback(fn(): Result => Result::successWithArray([
            'id' => 1, 'servarr_title_id' => $this->titleId, 'servarr_artist_id' => null, 'foreign_album_id' => null, 'connection_id' => $this->satelliteConnectionId,
        ]));

        $client = self::createStub(ServarrMonitorClient::class);
        foreach (['episodeFiles', 'episodes', 'movie', 'albumTrackFiles', 'albumMonitored'] as $method) {
            $client->method($method)->willReturnCallback(fn(): Result => $this->reads[$method] ?? Result::dependencyFailure('No answer for ' . $method . '.'));
        }
        $client->method('folderOf')->willReturnCallback(
            fn(ServarrContext $context, MonitorTarget $target, int $id): Result => $this->folders[$id] ?? Result::successWithString('/tv/Show'),
        );
        $client->method('setMonitored')->willReturnCallback($this->recordWrite(...));

        if ($httpFixture !== null) {
            $client = new ServarrMonitorClient($httpFixture->logger, $httpFixture->http, new ServarrFetchFailureTracker());
        }

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(): Connection => new Connection(
            'arr_main',
            'Main',
            $this->service,
            $this->connectionEnabled,
            'arr',
            8989,
            false,
            '',
            'key',
            '',
            [],
            $this->scanRequests,
        ));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://arr');

        $processor = new ServarrTrashUnmonitorProcessor(
            self::createStub(ResultHandler::class),
            $contexts,
            $satellites,
            $client,
            new TrashUnmonitorRepository($this->mainDatabase, $logger, $factory),
            new ServarrConnectionContextFactory($registry),
        );

        return new TrashUnmonitorCoordinator(
            new ServarrPathContexts($contexts),
            new MediaManagerTrashUnmonitors(MediaManagerPorts::keyed($processor)),
            new TrashUnmonitorRepository($this->mainDatabase, $logger, $factory),
            new ConnectionRepository($this->mainDatabase, $factory, $logger, new ConnectionTypeChangePurges(), new \App\Connections\Registry\ConnectionDataClearRepository($this->mainDatabase, $logger, $factory)),
            $registry,
            self::createStub(ResultHandler::class),
            $logger,
        );
    }

    /**
     * @param list<int> $ids
     * @return Result<null>
     */
    private function recordWrite(ServarrContext $context, MonitorTarget $target, array $ids, bool $monitored): Result
    {
        $this->writes[] = ['target' => $target, 'ids' => $ids, 'monitored' => $monitored];

        return $this->writeAnswer ?? Result::success('Set.');
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** A failed read refuses the trash before any monitor write. */
    #[DataProvider('failedRemoteReads')]
    public function testRemoteReadErrorsFailClosed(string $service, string $stage, bool $timeout): void
    {
        $this->service = $service;
        $responses = [];
        if ($stage === 'episodes') {
            $responses[] = ConnectionHttpFixture::response('[{"id":1,"path":"/tv/Show/S01E01.mkv"}]');
        }
        if ($stage === 'albumMonitored') {
            $responses[] = ConnectionHttpFixture::response('[{"id":1,"path":"/tv/Show/S01E01.mkv"}]');
        }
        $responses[] = $timeout ? ConnectionHttpFixture::response('', 0, 'Operation timed out')
            : ConnectionHttpFixture::response('{"message":"Forbidden"}', 403);
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), $responses);
        $processor = $this->processor($fixture);
        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        $applied = $processor->apply($plan);

        self::assertSame([null, [], [], [0], true, array_fill(0, count($responses), 'get'), 0], [
            $plan->target, $plan->unmonitor, $plan->itemsByKey, array_keys($plan->refusals), $applied->isNoOp(),
            array_column($fixture->requests, 0), $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'),
        ]);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function failedRemoteReads(): array
    {
        $cases = [];
        foreach (['episodeFiles' => 'sonarr', 'episodes' => 'sonarr', 'movie' => 'radarr', 'albumTrackFiles' => 'lidarr', 'albumMonitored' => 'lidarr'] as $stage => $service) {
            $cases[$stage . ' refusal'] = [$service, $stage, false];
            $cases[$stage . ' timeout'] = [$service, $stage, true];
        }
        return $cases;
    }

    /** A rejected write preserves the failure and records no completed unmonitor. */
    #[DataProvider('monitorWriteFailures')]
    public function testRemoteWriteErrorsFailClosed(bool $timeout): void
    {
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [
            ConnectionHttpFixture::response('[{"id":1,"path":"/tv/Show/S01E01.mkv"}]'),
            ConnectionHttpFixture::response('[{"id":58,"episodeFileId":1,"monitored":true}]'),
            $timeout ? ConnectionHttpFixture::response('', 0, 'Operation timed out') : ConnectionHttpFixture::response('', 403),
        ]);
        $processor = $this->processor($fixture);
        $result = $processor->apply($processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv'])));

        self::assertSame([false, 'runtime_failure', true, 0, ['episodeIds' => [58], 'monitored' => false]], [
            $result->isSuccess(), $result->getSubtype()?->value, str_contains($result->getMessage(), 'The file stays in place'),
            $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'), $fixture->requests[2][3],
        ]);
    }

    /** @return array<string, array{bool}> */
    public static function monitorWriteFailures(): array
    {
        return ['refusal' => [false], 'timeout' => [true]];
    }

    /** A connection lost between planning and applying refuses the unmonitor. */
    public function testAConnectionLostAfterPlanningMakesNoRemoteWrite(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        $plan = $processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv']));
        $this->connectionAvailable = false;
        $result = $processor->apply($plan);

        self::assertSame([false, 'runtime_failure', [], 0], [$result->isSuccess(), $result->getSubtype()?->value,
            $this->writes, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items')]);
    }

    /** A failed record restores monitoring before refusing every file in the plan. */
    #[DataProvider('recordFailures')]
    public function testRecordFailureRecoversMonitoringOrNamesTheUnmonitoredIds(string $service, bool $laterRecord, int $recoveryStatus): void
    {
        $this->service = $service;
        $target = ServarrTrashUnmonitorProcessor::monitorTargetFor($service);
        self::assertNotNull($target);
        $ids = $service === 'sonarr' ? [58, 59, 60] : [7];
        $idsKey = $target->value . 'Ids';
        $endpoint = match ($target) {
            MonitorTarget::Episode => '/episode/monitor',
            MonitorTarget::Movie => '/movie/editor',
            MonitorTarget::Album => '/album/monitor',
        };
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [
            ConnectionHttpFixture::response('', 202),
            ConnectionHttpFixture::response('', $recoveryStatus, $recoveryStatus === 0 ? 'Operation timed out' : null),
        ]);
        $processor = $this->processor($fixture);
        $plan = new TrashUnmonitorPlan(
            '/tv/Show',
            $target,
            $ids,
            [0 => [$ids[0]], 1 => $service === 'sonarr' ? [59, 60] : [7]],
            [0 => 10, 1 => 11],
            [],
            [],
            1,
        );
        $condition = $laterRecord ? ($service === 'sonarr' ? 'NEW.remote_id = 60' : 'NEW.media_file_id = 11') : '1';
        $this->exec("CREATE TRIGGER refuse_record BEFORE INSERT ON media_file_unmonitored_items
            WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'record refused'); END");

        $result = $processor->apply($plan);

        self::assertTrue($result->isFailure());
        self::assertSame('runtime_failure', $result->getSubtype()?->value);
        self::assertStringContainsString('record refused', $result->getMessage());
        self::assertStringContainsString('The files stay in place.', $result->getMessage());
        self::assertSame(['put', 'put'], array_column($fixture->requests, 0));
        self::assertSame('http://arr/api/' . ($service === 'lidarr' ? 'v1' : 'v3') . $endpoint, $fixture->requests[0][1]);
        self::assertSame($fixture->requests[0][1], $fixture->requests[1][1]);
        self::assertSame([$idsKey => $ids, 'monitored' => false], $fixture->requests[0][3]);
        self::assertSame([$idsKey => $ids, 'monitored' => true], $fixture->requests[1][3]);
        if ($recoveryStatus !== 200) {
            self::assertStringContainsString(ucfirst($service) . ' (Main) ' . $target->value . ' IDs ' . implode(', ', $ids) . ' remain unmonitored.', $result->getMessage());
            self::assertSame(
                $laterRecord ? ($service === 'sonarr' ? 2 : 1) : 0,
                $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'),
            );
            return;
        }
        self::assertStringNotContainsString('remain unmonitored', $result->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
        self::assertTrue($processor->afterRestore(10, '/tv/Show/restored.mkv')->isNoOp());
        self::assertTrue($processor->afterRestore(11, '/tv/Show/restored.mkv')->isNoOp());
        self::assertCount(2, $fixture->requests);
    }

    /** @return array<string, array{string, bool, int}> */
    public static function recordFailures(): array
    {
        $cases = [];
        foreach (['sonarr', 'radarr', 'lidarr'] as $service) {
            foreach ([false, true] as $laterRecord) {
                foreach ([200, 403, 0] as $status) {
                    $cases[$service . ($laterRecord ? ' later record ' : ' first record ') . $status] = [$service, $laterRecord, $status];
                }
            }
        }
        return $cases;
    }

    /** Successful records keep the restore information and make no recovery request. */
    #[DataProvider('recordSuccesses')]
    public function testSuccessfulRecordsNeedNoRecovery(string $service): void
    {
        $this->service = $service;
        $target = ServarrTrashUnmonitorProcessor::monitorTargetFor($service);
        self::assertNotNull($target);
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [ConnectionHttpFixture::response('', 202)]);
        $plan = new TrashUnmonitorPlan('/tv/Show', $target, [7], [0 => [7], 1 => [7]], [0 => 10, 1 => 11], [], [], 1);

        self::assertTrue($this->processor($fixture)->apply($plan)->isSuccess());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
        self::assertCount(1, $fixture->requests);
        self::assertSame([$target->value . 'Ids' => [7], 'monitored' => false], $fixture->requests[0][3]);
    }

    /** @return array<string, array{string}> */
    public static function recordSuccesses(): array
    {
        return ['sonarr' => ['sonarr'], 'radarr' => ['radarr'], 'lidarr' => ['lidarr']];
    }

    /** A failed cleanup reports the retained record after monitoring recovers. */
    public function testRecoveryReportsARecordCleanupFailure(): void
    {
        $fixture = new ConnectionHttpFixture(self::createStub(HttpClient::class), [ConnectionHttpFixture::response('', 202)]);
        $plan = new TrashUnmonitorPlan('/tv/Show', MonitorTarget::Episode, [58, 59], [0 => [58], 1 => [59]], [0 => 10, 1 => 11], [], [], 1);
        $this->exec("CREATE TRIGGER refuse_record BEFORE INSERT ON media_file_unmonitored_items
            WHEN NEW.media_file_id = 11 BEGIN SELECT RAISE(ABORT, 'record refused'); END");
        $this->exec("CREATE TRIGGER refuse_cleanup BEFORE DELETE ON media_file_unmonitored_items
            BEGIN SELECT RAISE(ABORT, 'cleanup refused'); END");

        $result = $this->processor($fixture)->apply($plan);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not clear the unmonitor record for media file 10', $result->getMessage());
        self::assertStringContainsString('The files stay in place.', $result->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
        self::assertCount(2, $fixture->requests);
        self::assertSame(['episodeIds' => [58, 59], 'monitored' => true], $fixture->requests[1][3]);
    }

    /** Sparse caller keys and duplicate tracked files preserve one unmonitor list. */
    public function testEpisodePlanPreservesCallerKeysAndDeduplicatesRemoteIds(): void
    {
        $this->sonarrSeries();
        $this->titleId = 1;
        $this->reads['episodes'] = Result::successWithArray([
            ['id' => 58, 'episodeFileId' => 1, 'monitored' => false],
            ['id' => 59, 'episodeFileId' => 1, 'monitored' => true],
            ['id' => 60, 'episodeFileId' => 2, 'monitored' => true],
        ]);
        $plan = $this->processor()->plan('/tv/Show', [
            5 => ['mediaFileId' => 10, 'path' => '/tv/Show/S01E01.mkv'],
            9 => ['mediaFileId' => 11, 'path' => '/tv/Show/S01E02-E03.mkv'],
            12 => ['mediaFileId' => null, 'path' => '/tv/Show/S01E01.mkv'],
        ]);
        self::assertSame([59, 60], $plan->unmonitor);
        self::assertSame([5 => [59], 9 => [60], 12 => [59]], $plan->itemsByKey);
        self::assertSame([5 => 10, 9 => 11, 12 => null], $plan->mediaFileIds);
    }

    /** A Radarr plan records only the tracked movie under its caller's key. */
    public function testMoviePlanPreservesSparseCallerKeysAndAlreadyUnmonitoredState(): void
    {
        $this->service = 'radarr';
        $this->titleId = 1;
        $files = [5 => ['mediaFileId' => 10, 'path' => '/tv/Show/S01E01.mkv']];
        $this->reads['movie'] = Result::successWithArray(['monitored' => true, 'fileId' => 4, 'filePath' => '/tv/Show/S01E01.mkv']);
        $plan = $this->processor()->plan('/tv/Show', $files);
        self::assertSame([[1], [5 => [1]], []], [$plan->unmonitor, $plan->itemsByKey, $plan->refusals]);
        $this->reads['movie'] = Result::successWithArray(['monitored' => false, 'fileId' => 4, 'filePath' => '/tv/Show/S01E01.mkv']);
        $plan = $this->processor()->plan('/tv/Show', $files);
        self::assertSame([[], [], []], [$plan->unmonitor, $plan->itemsByKey, $plan->refusals]);
    }

    /** Duplicate local paths cannot make a partial Lidarr album appear complete. */
    public function testDuplicateTrackSelectionStillRefusesTheMissingAlbumTrack(): void
    {
        $this->service = 'lidarr';
        $this->reads['albumTrackFiles'] = Result::successWithArray([
            ['id' => 1, 'path' => '/tv/Show/S01E01.mkv'], ['id' => 2, 'path' => '/tv/Show/S01E02-E03.mkv'],
        ]);
        $this->reads['albumMonitored'] = Result::successWithBool(true);
        $plan = $this->processor()->plan('/tv/Show', [
            5 => ['mediaFileId' => 10, 'path' => '/tv/Show/S01E01.mkv'],
            9 => ['mediaFileId' => 10, 'path' => '/tv/Show/S01E01.mkv'],
        ]);
        self::assertSame([[], [], [5, 9]], [$plan->unmonitor, $plan->itemsByKey, array_keys($plan->refusals)]);
    }


    /** Restoring through a disabled connection clears tracking without sending a monitor write. */
    public function testDisabledRestoreConnectionDoesNotMonitorAgain(): void
    {
        $this->sonarrSeries();
        $processor = $this->processor();
        self::assertTrue($processor->apply($processor->plan('/tv/Show', $this->files([10 => 'S01E01.mkv'])))->isSuccess());
        $this->writes = [];
        $this->connectionEnabled = false;
        self::assertTrue($processor->afterRestore(10, '/tv/Show/restored.mkv')->isSuccess());
        self::assertSame([], $this->writes);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_unmonitored_items'));
    }

    public function testUnsupportedTargetMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $context = self::createStub(ServarrContext::class);
            $context->method('getType')->willReturn('fakeserver');
            $contexts = self::createStub(ServarrContextProcessor::class);
            $contexts->method('create')->willReturn($context);
            $registry = self::createStub(ConnectionRegistry::class);
            $logger = self::createStub(LoggerInterface::class);
            $factory = new SqliteRunnerFactory();
            $processor = new ServarrTrashUnmonitorProcessor(
                self::createStub(ResultHandler::class),
                $contexts,
                self::createStub(MediaManagerSatelliteRepository::class),
                self::createStub(ServarrMonitorClient::class),
                new TrashUnmonitorRepository($this->mainDatabase, $logger, $factory),
                new ServarrConnectionContextFactory($registry),
            );
            self::assertSame(['Fake Server has nothing to unmonitor.'], $processor->plan('/tv/Show', [])->notes);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
