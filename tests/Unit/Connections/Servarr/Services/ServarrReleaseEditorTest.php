<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\Cli\RunOptions;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Connections\Servarr\Services\ServarrReleaseTargetFactory;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;

final class ServarrReleaseEditorTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testInspectVerifiesCurrentRemotePathsBeforeOfferingUpdates(): void
    {
        $satellites = $this->createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findFileByMediaFileId')->willReturnCallback(static fn(int $id): MediaManagerFileRecord
            => self::assertSucceeded(MediaManagerFileRecord::fromRow(['media_file_id' => $id, 'connection_id' => 1, 'remote_file_id' => (string) (100 + $id), 'service' => 'sonarr'])));
        $registry = $this->registry();
        $connections = $this->connections();
        $catalog = $this->createMock(ServarrQualityDefinitionClient::class);
        $catalog->expects(self::once())->method('choices')->willReturn(Result::successWithArray(ReleaseEditFixtureFactory::target()->choices));
        $files = $this->createMock(ServarrFilesClient::class);
        $files->expects(self::once())->method('getFilesByIds')->with(self::anything(), [101, 102])->willReturn(Result::successWithArray([
            ReleaseEditFixtureFactory::target(id: 1)->file, ReleaseEditFixtureFactory::target(id: 2)->file,
        ]));
        $editor = $this->editor($satellites, $registry, $connections, $catalog, $files);
        $selection = $editor->inspect([1 => '/media/1.mkv', 2 => '/media/moved.mkv']);
        self::assertSame([1], array_keys($selection->targets));
        self::assertSame([1, 2], $selection->connectedIds);
        self::assertStringContainsString('no longer matches', $selection->unavailable[2]);
    }

    public function testDisabledOrKeylessConnectionsDoNotFetchOrEnableUpdates(): void
    {
        foreach ([false, true] as $enabled) {
            $satellites = $this->createStub(MediaManagerSatelliteRepository::class);
            $satellites->method('findFileByMediaFileId')->willReturn(self::assertSucceeded(MediaManagerFileRecord::fromRow([
                'connection_id' => 1, 'remote_file_id' => '101', 'service' => 'sonarr',
            ])));
            $registry = $this->registry($enabled, $enabled ? '' : 'test-key');
            $connections = $this->connections();
            $catalog = $this->createMock(ServarrQualityDefinitionClient::class);
            $catalog->expects(self::never())->method('choices');
            $files = $this->createMock(ServarrFilesClient::class);
            $files->expects(self::never())->method('getFilesByIds');
            $selection = $this->editor($satellites, $registry, $connections, $catalog, $files)->inspect([1 => '/media/1.mkv']);
            self::assertSame([], $selection->connectedIds);
            self::assertSame([], $selection->targets);
            self::assertSame(
                [1 => $enabled ? 'The connection "Sonarr" has no API key.' : 'The matching Sonarr or Radarr connection is unavailable or disabled.'],
                $selection->unavailable,
            );
        }
    }

    public function testUpdateReusesEditorAndRefreshesSuccessfulFilesInOneBatch(): void
    {
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::exactly(2))->method('refreshReleaseSnapshot')->willReturnCallback(
            static function (int $id, int $connection, int $remote, array $data): Result {
                self::assertContains($id, [1, 2]);
                self::assertSame(1, $connection);
                self::assertSame(100 + $id, $remote);
                self::assertSame('REMOTE-' . $id, $data['release_group']);
                return Result::successWithInt(1);
            },
        );
        $files = $this->createMock(ServarrFilesClient::class);
        $files->expects(self::exactly(2))->method('invalidate');
        $files->expects(self::once())->method('getFilesByIds')->with(self::anything(), [101, 102])
            ->willReturn(Result::successWithArray([ReleaseEditFixtureFactory::target(id: 2)->file, ReleaseEditFixtureFactory::target()->file]));
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('put')->with(
            'http://sonarr/api/v3/episodefile/editor',
            ['X-Api-Key: test-key'],
            ['releaseGroup' => 'NEW', 'episodeFileIds' => [101, 102]],
        )->willReturn(['ok' => true, 'status' => 202, 'body' => '{}', 'error' => null]);
        $editor = $this->editor(
            $satellites,
            $this->registry(),
            $this->connections(),
            $this->createStub(ServarrQualityDefinitionClient::class),
            $files,
            $http,
        );
        $selection = new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target(), 2 => ReleaseEditFixtureFactory::target(id: 2)]);
        self::assertSame(['updated' => [1, 2], 'failed' => []], $editor->update(
            $selection,
            [1 => ['releaseGroup' => 'NEW'], 2 => ['releaseGroup' => 'NEW']],
        ));
    }

    public function testRemoteFailuresDoNotRefreshSnapshotsAndAreReportedPerFile(): void
    {
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::never())->method('refreshReleaseSnapshot');
        $files = $this->createMock(ServarrFilesClient::class);
        $files->expects(self::never())->method('getFilesByIds');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('put')->willReturn(['ok' => false, 'status' => 500, 'body' => '', 'error' => 'offline']);
        $editor = $this->editor(
            $satellites,
            $this->registry(),
            $this->connections(),
            $this->createStub(ServarrQualityDefinitionClient::class),
            $files,
            $http,
        );
        $result = $editor->update(new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target()]), [1 => ['releaseGroup' => 'NEW']]);
        self::assertSame([], $result['updated']);
        self::assertSame([1], array_keys($result['failed']));
    }

    private function connections(): ConnectionRepository
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, name TEXT, deleted_at TEXT)');
        $db->exec("INSERT INTO connections VALUES (1, 'sonarr', 'sonarr', 'Sonarr', NULL)");
        $main = $this->createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        return new ConnectionRepository(
            $main,
            new \App\Core\Database\SqliteRunnerFactory(),
            $this->createStub(LoggerInterface::class),
            $this->createStub(\App\Connections\Registry\ConnectionTypeChangePurge::class),
            new \App\Connections\Registry\ConnectionDataClearRepository($main, $this->createStub(LoggerInterface::class), new \App\Core\Database\SqliteRunnerFactory()),
        );
    }

    private function registry(bool $enabled = true, string $key = 'test-key'): ConnectionRegistry
    {
        $registry = $this->createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection(
            'sonarr',
            'Sonarr',
            'sonarr',
            $enabled,
            'sonarr',
            8989,
            false,
            '',
            $key,
            '',
        ));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://sonarr');
        return $registry;
    }

    private function editor(
        MediaManagerSatelliteRepository $satellites,
        ConnectionRegistry $registry,
        ConnectionRepository $connections,
        ServarrQualityDefinitionClient $catalog,
        ServarrFilesClient $files,
        ?HttpClient $http = null,
    ): ServarrReleaseEditor {
        $options = $this->createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        return new ServarrReleaseEditor(
            $satellites,
            $connections,
            $registry,
            new ServarrConnectionContextFactory($registry),
            $files,
            $catalog,
            new ServarrFileEditorProcessor($options, $this->createStub(LoggerInterface::class), $http ?? $this->createStub(HttpClient::class)),
            $this->createStub(ResultHandler::class),
            new ServarrReleaseTargetFactory(),
        );
    }
}
