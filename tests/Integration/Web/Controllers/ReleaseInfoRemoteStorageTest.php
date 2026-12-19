<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\Cli\RunOptions;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Connections\Servarr\Services\ServarrReleaseTargetFactory;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Core\Cache\VersionedCache;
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
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFactsMerger;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\ReleaseEditService;
use App\Web\Services\ReleaseEditStateFactory;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;

/** Exercises release edits through fake HTTP and the current SQLite schema. */
final class ReleaseInfoRemoteStorageTest extends TestCase
{
    private SqliteConnection $db;
    private string $scenario;
    /** @var array{}|array{fileIds: list<int>, retry: bool, dirtyFields: list<string>, fields: array<string, array{value: mixed}>, errorMessage: string} */
    private array $rendered = [];
    /** @var list<array<string, mixed>> */
    private array $puts = [];

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @param list<int> $accepted */
    #[DataProvider('remoteOutcomes')]
    public function testRemoteOutcomeControlsSnapshotsOverridesAndRetrySelection(string $type, string $scenario, array $accepted): void
    {
        $controller = $this->controller($type, $scenario);
        $response = $controller->dialogPost(new Request('POST', '/x', [], [], [
            'file_ids' => ['1', '2'], 'changed' => ['release_group', 'notes'],
            'release_group' => 'NEW', 'notes' => 'Keep locally', 'update_remote' => '1',
        ]));
        $rows = [];
        for ($id = 1; $id <= 2; $id++) {
            $rows[$id] = [
                $this->db->querySingle('SELECT release_group FROM media_file_releases WHERE media_file_id = ' . $id),
                $this->db->querySingle('SELECT notes FROM media_file_releases WHERE media_file_id = ' . $id),
                $this->db->querySingle('SELECT overrides_json FROM media_file_releases WHERE media_file_id = ' . $id),
                $this->db->querySingle('SELECT release_group FROM mediamanager_files WHERE media_file_id = ' . $id),
            ];
        }
        $expectedRows = [];
        for ($id = 1; $id <= 2; $id++) {
            $success = in_array($id, $accepted, true);
            $expectedRows[$id] = ['NEW', 'Keep locally', $success ? '["notes"]' : '["release_group","notes"]',
                $success ? 'NEW' : 'OLD-' . $id];
        }
        $failed = array_values(array_diff([1, 2], $accepted));
        $failureMessage = match ($scenario) {
            'missing' => 'The remote update succeeded, but the refreshed file record is unavailable.',
            'reread-timeout', 'changed-match' => 'The remote update succeeded, but its stored snapshot could not be refreshed.',
            default => 'The remote update failed in Fake.',
        };
        $updated = count($accepted) === 0 ? '' : '1 file was updated in Sonarr or Radarr. ';
        $error = 'Local release info was saved. ' . $updated . $failureMessage . NameMark::fromStars(' *Retry Update* applies only to the files that failed.');
        $idField = $type === 'sonarr' ? 'episodeFileIds' : 'movieFileIds';
        self::assertSame([
            'rows' => $expectedRows,
            'puts' => [['releaseGroup' => 'NEW', $idField => [101, 102]]],
            'retry' => $failed === [] ? [] : [$failed, true, ['release_group', 'notes'], 'NEW', 'Keep locally', $error],
            'trigger' => ['ctx:releaseEdited' => ['count' => 2, 'remoteUpdated' => count($accepted), 'localOnly' => 0, 'renameQueued' => false]],
        ], [
            'rows' => $rows, 'puts' => $this->puts,
            'retry' => $this->rendered === [] ? [] : [
                $this->rendered['fileIds'], $this->rendered['retry'], $this->rendered['dirtyFields'],
                $this->rendered['fields']['release_group']['value'], $this->rendered['fields']['notes']['value'],
                $this->rendered['errorMessage'],
            ],
            'trigger' => json_decode($response->getHeaders()['HX-Trigger-After-Swap'] ?? 'null', true),
        ]);
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function remoteOutcomes(): iterable
    {
        foreach (['sonarr', 'radarr'] as $type) {
            yield $type . ' refused' => [$type, 'refused', []];
            yield $type . ' timeout' => [$type, 'timeout', []];
            yield $type . ' partial reread' => [$type, 'missing', [1]];
            yield $type . ' reread timeout' => [$type, 'reread-timeout', []];
            yield $type . ' changed match' => [$type, 'changed-match', [1]];
            yield $type . ' accepted' => [$type, 'accepted', [1, 2]];
        }
    }

    /** Builds the controller with real adapters and isolated storage. */
    private function controller(string $type, string $scenario): ReleaseInfoController
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'fake', 'Fake', '" . $type . "')");
        for ($id = 1; $id <= 2; $id++) {
            $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES (" . $id . ", '/media/" . $id . ".mkv', '" . $id . ".mkv', 'mkv', 1, 1, '2026-10-08 00:00:00')");
        }
        $satellites = new MediaManagerSatelliteRepository(
            $main,
            $logger,
            $runners,
            self::createStub(VersionedCache::class),
            new MediaIdentityRepository($main, $logger, $runners),
            resultHandler: new \App\Core\Utils\ResultHandler($logger),
        );
        for ($id = 1; $id <= 2; $id++) {
            $satellites->upsertFile($id, 1, ['service' => $type, 'remote_file_id' => (string) (100 + $id),
                'release_group' => 'OLD-' . $id], '2026-10-08 00:00:00');
        }
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection('fake', 'Fake', $type, true, 'fake', 80, false, '', 'fake-key', ''));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://fake');
        $http = self::createStub(HttpClient::class);
        $this->scenario = $scenario;
        $http->method('put')->willReturnCallback($this->editResponse(...));
        $http->method('get')->willReturnCallback(function (string $url) use ($type, $scenario): array {
            $quality = ['id' => 7, 'name' => 'WEBDL-1080p', 'source' => 'web', 'resolution' => 1080];
            if (str_ends_with($url, '/qualitydefinition')) {
                return ['ok' => true, 'status' => 200, 'body' => json_encode([['quality' => $quality]]), 'error' => null];
            }
            if ($this->puts !== [] && $scenario === 'reread-timeout') {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out'];
            }
            $rows = [];
            for ($id = 1; $id <= 2; $id++) {
                if ($this->puts !== [] && $scenario === 'missing' && $id === 2) {
                    continue;
                }
                $rows[] = ['id' => 100 + $id, 'path' => '/media/' . $id . '.mkv',
                    $type === 'sonarr' ? 'seriesId' : 'movieId' => 8,
                    'releaseGroup' => $this->puts === [] ? 'OLD-' . $id : 'NEW',
                    'quality' => ['quality' => $quality, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]]];
            }
            return ['ok' => true, 'status' => 200, 'body' => json_encode($rows), 'error' => null];
        });
        $tracker = new ServarrFetchFailureTracker();
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        $handler = self::createStub(ResultHandler::class);
        $remote = new ServarrReleaseEditor(
            $satellites,
            new ConnectionRepository($main, $runners, $logger, self::createStub(ConnectionTypeChangePurge::class), new \App\Connections\Registry\ConnectionDataClearRepository($main, $logger, $runners)),
            $registry,
            new ServarrConnectionContextFactory($registry),
            new ServarrFilesClient($logger, $http, $tracker),
            new ServarrQualityDefinitionClient($logger, $http, $tracker),
            new ServarrFileEditorProcessor($options, $logger, $http),
            $handler,
            new ServarrReleaseTargetFactory(),
        );
        $parser = new ReleaseFactsParser();
        $releases = new MediaFileReleaseRepository($main, $logger, $runners, $parser, new ReleaseFactsMerger(), new \App\Core\Utils\ResultHandler($logger), new \App\Library\Release\ReleaseFactsCorrector($parser), new \App\Library\Release\ReleaseNameHistoryReader($main, $logger, $runners));
        $paths = self::createStub(MediaFileRepository::class);
        $paths->method('findLiveFilePathsByIds')->willReturnCallback(
            fn(array $ids): Result => Result::successWithArray($this->selectedPaths(array_values(array_filter($ids, is_int(...))))),
        );
        $scope = self::createStub(MediaFileScopeRepository::class);
        $titles = self::createStub(TitlePathResolver::class);
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('fake-csrf');
        $views = self::createStub(ViewRenderer::class);
        $views->method('render')->willReturnCallback(
            /** @param array{fileIds: list<int>, retry: bool, dirtyFields: list<string>, fields: array<string, array{value: mixed}>, errorMessage: string} $data */
            function (string $template, array $data): string {
                $this->rendered = $data;
                return '<form></form>';
            },
        );
        return new ReleaseInfoController(
            $paths,
            $scope,
            new ReleaseEditService($releases, $parser, MediaManagerPorts::servarrReleases($remote, $satellites), $handler, new ReleaseEditStateFactory()),
            $titles,
            new MixedEditSelectionResolver($scope, $titles),
            $csrf,
            $views,
            $logger,
            $handler,
            self::createStub(MediaManagerRenameLauncher::class),
        );
    }

    /** Produces the fake editor response and applies a concurrent match change.
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, body: string, error: ?string}
     */
    private function editResponse(string $url, array $headers, array $payload): array
    {
        $this->puts[] = $payload;
        if ($this->scenario === 'changed-match') {
            $this->db->exec("UPDATE mediamanager_files SET remote_file_id = '999' WHERE media_file_id = 2");
        }
        return match ($this->scenario) {
            'refused' => ['ok' => false, 'status' => 422, 'body' => 'refused', 'error' => null],
            'timeout' => ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out'],
            default => ['ok' => true, 'status' => 202, 'body' => '{}', 'error' => null],
        };
    }

    /** Returns selected file paths without a filesystem lookup.
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function selectedPaths(array $ids): array
    {
        return array_intersect_key([1 => '/media/1.mkv', 2 => '/media/2.mkv'], array_flip($ids));
    }
}
