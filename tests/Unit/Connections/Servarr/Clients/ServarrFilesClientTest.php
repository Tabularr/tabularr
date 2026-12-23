<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

final class ServarrFilesClientTest extends TestCase
{
    public function testHydratingSuppliedRowsKeepsFieldDriftHandlingWithoutSeedingTheRequestCache(): void
    {
        $payload = [[
            'id' => 9, 'artistId' => 7, 'albumId' => 11, 'path' => '/music/track.flac',
            'quality' => ['quality' => ['name' => 'FLAC']],
            'customFormats' => [['id' => 95, 'name' => 'Lossless']],
            'futureField' => 'inert',
        ]];
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')
            ->with('http://lidarr/api/v1/trackfile?artistId=7', ['X-Api-Key: api-key'])
            ->willReturn([
                'ok' => true, 'status' => 200, 'body' => json_encode($payload, JSON_THROW_ON_ERROR), 'error' => null,
            ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('Unknown lidarr file field'), 'ServarrFilesClient');
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrFilesClient($logger, $http, $failures);
        $context = $this->createContext('lidarr', 'http://lidarr');

        $hydrated = $client->hydrateFiles($context, [...$payload, null]);
        $fetched = $client->getFiles($context, 7);

        self::assertEquals($fetched, $hydrated);
        self::assertSame(9, $hydrated[0]->id);
        self::assertSame(7, $hydrated[0]->titleId);
        self::assertSame([['id' => 95, 'name' => 'Lossless']], $hydrated[0]->customFormats);
        self::assertSame(0, $failures->count());
    }

    /**
     * Sonarr on Windows separates the folders of a file's own path with backslashes, which a
     * Tabularr on Linux read as one file name, so it matched none of the files in season folders.
     * On Linux a backslash is part of a name, so there the path stays as Sonarr gave it.
     */
    public function testThePathBelowTheTitleFolderComesWithForwardSlashesFromWindows(): void
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $client = new ServarrFilesClient(self::createStub(LoggerInterface::class), self::createStub(HttpClient::class), new ServarrFetchFailureTracker());
        $relative = static fn(string $remote, string $path): string => $client->hydrateFiles(
            new ServarrContext($meta, '/media/Series/AC DC', 'http://sonarr', 'key', pathMappings: [['remote' => $remote, 'local' => '/media/Series']]),
            [['id' => 1, 'seriesId' => 3, 'relativePath' => $path]],
        )[0]->relativePath;

        self::assertSame('Season 01/AC DC - S01E01.mkv', $relative('D:\\TV', 'Season 01\\AC DC - S01E01.mkv'));
        self::assertSame('Season 01/AC DC - S01E01.mkv', $relative('\\\\nas\\TV', 'Season 01\\AC DC - S01E01.mkv'));
        self::assertSame('Season 01/AC\\DC - S01E01.mkv', $relative('/tv', 'Season 01/AC\\DC - S01E01.mkv'));
    }

    public function testGetFilesHydratesSonarrPayloadIntoModelsAndCachesResults(): void
    {
        $payload = [[
            'seriesId'            => 9522,
            'seasonNumber'        => 1,
            'relativePath'        => 'Season 01/example.mkv',
            'path'                => '/media/Series/example.mkv',
            'size'                => 91842471,
            'dateAdded'           => '2025-03-25T01:47:44Z',
            'releaseGroup'        => 'cLT',
            'languages'           => [
                ['id' => 1, 'name' => 'English'],
                ['id' => 8, 'name' => 'Japanese'],
            ],
            'quality'             => [
                'quality'  => ['id' => 2, 'name' => 'DVD'],
                'revision' => ['version' => 1],
            ],
            'customFormats'       => [
                ['id' => 95, 'name' => '5.1 Surround'],
                ['id' => 87, 'name' => 'AAC'],
            ],
            'customFormatScore'   => 5100,
            'indexerFlags'        => 0,
            'releaseType'         => 'singleEpisode',
            'mediaInfo'           => [
                'audioCodec' => 'AAC',
                'videoCodec' => 'x265',
            ],
            'qualityCutoffNotMet' => false,
            'id'                  => 1265538,
        ]];

        $httpClient = $this->createMock(HttpClient::class);
        $httpClient->expects($this->once())
            ->method('get')
            ->with('http://sonarr/api/v3/episodefile?seriesId=9522', ['X-Api-Key: api-key'])
            ->willReturn([
                'ok'     => true,
                'status' => 200,
                'body'   => json_encode($payload, JSON_THROW_ON_ERROR),
                'error'  => null,
            ]);

        $logger = self::createStub(LoggerInterface::class);

        $client = new ServarrFilesClient($logger, $httpClient, new ServarrFetchFailureTracker());
        $context = $this->createContext('sonarr', 'http://sonarr');

        $firstResult = $client->getFiles($context, 9522);
        $secondResult = $client->getFiles($context, 9522);

        $this->assertCount(1, $firstResult);
        $this->assertContainsOnlyInstancesOf(ServarrApiFile::class, $firstResult);
        $this->assertSame($firstResult[0], $secondResult[0]);

        $file = $firstResult[0];
        $this->assertSame(9522, $file->titleId);
        $this->assertSame(1, $file->seasonNumber);
        $this->assertSame('Season 01/example.mkv', $file->relativePath);
        $this->assertSame('/media/Series/example.mkv', $file->path);
        $this->assertSame('cLT', $file->releaseGroup);
        $this->assertSame('', $file->edition);
        $this->assertSame(5100, $file->customFormatScore);
        $this->assertSame('singleEpisode', $file->releaseType);
        $this->assertFalse($file->qualityCutoffNotMet);
        $this->assertSame(1265538, $file->id);
    }

    public function testGetFilesIngestsFilesCarryingUnknownFieldsAndReportsTheDriftOnce(): void
    {
        // One file carries an unexpected field (API shape drift), one is clean. Both are
        // ingested: hydrateFile() reads only the keys it knows, so an added field is
        // inert. Skipping the record was not. A Servarr upgrade adds the new field to
        // EVERY file, so dropping drifted records turned a cosmetic API change into a
        // total file-sync outage for every title on that server. The drift is reported
        // once per (connection, field-set), not once per file.
        $cleanFile = [
            'movieId'             => 14630,
            'relativePath'        => 'clean.mkv',
            'path'                => '/media/Videos/clean.mkv',
            'size'                => 764705633,
            'dateAdded'           => '2023-04-18T07:32:00Z',
            'edition'             => '',
            'languages'           => [],
            'quality'             => [],
            'customFormats'       => [],
            'customFormatScore'   => 110,
            'indexerFlags'        => 0,
            'mediaInfo'           => [],
            'qualityCutoffNotMet' => false,
            'id'                  => 27796,
        ];
        $driftedFile = array_merge($cleanFile, ['id' => 27795, 'unexpectedField' => 'boom']);
        $payload = [$driftedFile, $cleanFile];

        $httpClient = self::createStub(HttpClient::class);
        $httpClient->method('get')->willReturn([
            'ok'     => true,
            'status' => 200,
            'body'   => json_encode($payload, JSON_THROW_ON_ERROR),
            'error'  => null,
        ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Unknown radarr file field'));

        $client = new ServarrFilesClient($logger, $httpClient, new ServarrFetchFailureTracker());

        $files = $client->getFiles($this->createContext('radarr', 'http://radarr'), 14630);

        $this->assertCount(2, $files, 'Both the drifted and the clean file are ingested.');
        $this->assertSame([27795, 27796], [$files[0]->id, $files[1]->id]);
        // The unmapped key is inert: the drifted file maps exactly like the clean one.
        $this->assertSame('/media/Videos/clean.mkv', $files[0]->path);
        $this->assertSame(110, $files[0]->customFormatScore);
    }

    public function testGetPathsUsesRelativePathForSonarrAndAbsolutePathForRadarr(): void
    {
        $logger = self::createStub(LoggerInterface::class);

        $sonarrHttpClient = self::createStub(HttpClient::class);
        $sonarrHttpClient->method('get')->willReturn([
            'ok'     => true,
            'status' => 200,
            'body'   => json_encode([[
                'seriesId'            => 9522,
                'seasonNumber'        => 1,
                'relativePath'        => 'Season 01/example.mkv',
                'path'                => '/media/Series/example.mkv',
                'size'                => 1,
                'dateAdded'           => '2025-03-25T01:47:44Z',
                'releaseGroup'        => 'cLT',
                'languages'           => [],
                'quality'             => [],
                'customFormats'       => [],
                'customFormatScore'   => 0,
                'indexerFlags'        => 0,
                'releaseType'         => 'singleEpisode',
                'mediaInfo'           => [],
                'qualityCutoffNotMet' => false,
                'id'                  => 10,
            ]], JSON_THROW_ON_ERROR),
            'error'  => null,
        ]);

        $radarrHttpClient = self::createStub(HttpClient::class);
        $radarrHttpClient->method('get')->willReturn([
            'ok'     => true,
            'status' => 200,
            'body'   => json_encode([[
                'movieId'             => 14630,
                'relativePath'        => 'movie.mkv',
                'path'                => '/media/Videos/movie.mkv',
                'size'                => 1,
                'dateAdded'           => '2023-04-18T07:32:00Z',
                'edition'             => '',
                'languages'           => [],
                'quality'             => [],
                'customFormats'       => [],
                'customFormatScore'   => 0,
                'indexerFlags'        => 0,
                'mediaInfo'           => [],
                'qualityCutoffNotMet' => false,
                'id'                  => 20,
            ]], JSON_THROW_ON_ERROR),
            'error'  => null,
        ]);

        $sonarrClient = new ServarrFilesClient($logger, $sonarrHttpClient, new ServarrFetchFailureTracker());
        $radarrClient = new ServarrFilesClient($logger, $radarrHttpClient, new ServarrFetchFailureTracker());

        $this->assertSame(
            ['Season 01/example.mkv'],
            $sonarrClient->getPaths($this->createContext('sonarr', 'http://sonarr'), 9522),
        );
        $this->assertSame(
            ['/media/Videos/movie.mkv'],
            $radarrClient->getPaths($this->createContext('radarr', 'http://radarr'), 14630),
        );
    }

    private function createContext(string $type, string $baseUrl): ServarrContext
    {
        /* @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType($type), '/tmp/title', $baseUrl, 'api-key');
    }

}
