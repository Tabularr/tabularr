<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager;

use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrCustomFormatProcessor;
use App\Connections\Servarr\Updates\LidarrUpdateProcessor;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Connections\Servarr\Updates\ServarrFolderRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\NoOwedPathSender;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Verifies moved title identities with two service instances and real satellite queries. */
final class ServarrInstanceScopeTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private const string OLD_PATH = '/movies/Old {tmdb-123}';
    private const string NEW_PATH = '/movies/New {tmdb-123}';
    private MediaManagerSatelliteRepository $satellites;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (10, 'hd', 'HD', 'radarr'), (20, '4k', '4K', 'radarr')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
            VALUES (1, '/movies/New {tmdb-123}', 'movie', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES (1, 10, 'radarr', '111', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $cache = self::createStub(VersionedCache::class);
        $factory = new SqliteRunnerFactory();
        $this->satellites = new MediaManagerSatelliteRepository(
            $this->library,
            $this->logger,
            $factory,
            $cache,
            new MediaIdentityRepository($this->library, $this->logger, $factory),
            new ResultHandler($this->logger),
        );
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** An already moved title with only the other instance's row cannot send a folder update. */
    public function testFallbackNeverSendsTheOtherInstancesId(): void
    {
        $context = $this->context(20);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $rename = $this->createMock(ServarrFolderRenameProcessor::class);
        $rename->expects(self::never())->method('updateItemPath');
        self::assertFalse($this->processor($contexts, $rename)->syncTitleFolderPath(self::OLD_PATH, self::NEW_PATH, rescan: false));
    }

    /** A fallback with both satellites uses the destination's own remote id. */
    public function testFallbackWithItsOwnRowUsesItsOwnId(): void
    {
        $this->addDestinationRow();
        $context = $this->context(20);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $rename = $this->createMock(ServarrFolderRenameProcessor::class);
        $rename->expects(self::once())->method('updateItemPath')->with($context, 211, self::NEW_PATH, false)->willReturn(true);
        self::assertTrue($this->processor($contexts, $rename)->syncTitleFolderPath(self::OLD_PATH, self::NEW_PATH, rescan: false));
    }

    /** A move inside one instance updates the local path, pushes its own id and rescans. */
    public function testSameInstanceMoveUpdatesAndRescans(): void
    {
        $this->addDestinationRow();
        $this->db->exec("UPDATE media_titles SET title_path = '/movies/Old {tmdb-123}' WHERE id = 1");
        $context = $this->context(20);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $contexts->method('extractExternalId')->willReturn('123');
        $rename = $this->createMock(ServarrFolderRenameProcessor::class);
        $rename->expects(self::once())->method('updateItemPath')->with($context, 211, self::NEW_PATH, false)->willReturn(true);
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('sendRescanCommand')->with($context, 211, 'RescanMovie')->willReturn(true);
        self::assertTrue($this->processor($contexts, $rename, $commands)->syncTitleFolderPath(self::OLD_PATH, self::NEW_PATH));
        self::assertSame(self::NEW_PATH, $this->db->querySingle('SELECT title_path FROM media_titles WHERE id = 1'));
    }

    /** A cross-instance move keeps its local relocation and refuses the external write. */
    public function testCrossInstanceMoveStillRefuses(): void
    {
        $this->db->exec("UPDATE media_titles SET title_path = '/movies/Old {tmdb-123}' WHERE id = 1");
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnOnConsecutiveCalls($this->context(10), $this->context(20));
        $rename = $this->createMock(ServarrFolderRenameProcessor::class);
        $rename->expects(self::never())->method('updateItemPath');
        self::assertFalse($this->processor($contexts, $rename)->syncTitleFolderPath(self::OLD_PATH, self::NEW_PATH));
        self::assertSame(self::NEW_PATH, $this->db->querySingle('SELECT title_path FROM media_titles WHERE id = 1'));
    }

    /** A mismatched row is refused even if a repository violates its connection scope. */
    public function testFoundRowMustBelongToTheTargetContext(): void
    {
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($this->context(20));
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray([
            'id' => 1, 'connection_id' => 10, 'servarr_title_id' => 111,
        ]));
        $satellites->method('updateTitlePathById')->willReturn(Result::successWithInt(1));
        $this->satellites = $satellites;
        $rename = $this->createMock(ServarrFolderRenameProcessor::class);
        $rename->expects(self::never())->method('updateItemPath');
        self::assertFalse($this->processor($contexts, $rename)->syncTitleFolderPath(self::OLD_PATH, self::NEW_PATH, rescan: false));
        self::assertNotEmpty($this->logger->entries);
    }

    private function addDestinationRow(): void
    {
        $this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES (1, 20, 'radarr', '211', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
    }

    private function context(int $id): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/movies', 'http://spy.invalid/' . $id, 'spy-key', $id, scanRequests: ScanRequests::All);
    }

    /** Builds the facade with real SQL and remote collaborators that cannot contact a service. */
    private function processor(
        ServarrContextProcessor $contexts,
        ServarrFolderRenameProcessor $rename,
        ?ServarrCommandProcessor $commands = null,
    ): ServarrProcessor {
        $lookup = self::createStub(ServarrTitleResolver::class);
        $lookup->method('resolve')->willReturn(Result::successWithArray(['id' => 211]));
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('readHeldItem')->willReturn(Result::successWithArray(['id' => 211]));
        return new ServarrProcessor(
            $this->logger,
            $contexts,
            $lookup,
            $commands ?? self::createStub(ServarrCommandProcessor::class),
            self::createStub(ServarrTagProcessor::class),
            $rename,
            self::createStub(ServarrCustomFormatProcessor::class),
            self::createStub(ServarrFilesClient::class),
            self::createStub(ServarrFileEditorProcessor::class),
            $this->satellites,
            self::createStub(LidarrUpdateProcessor::class),
            new ResultHandler($this->logger),
            $holder,
            new NoOwedPathSender(),
            self::createStub(ServarrLanguageClient::class),
        );
    }
}
