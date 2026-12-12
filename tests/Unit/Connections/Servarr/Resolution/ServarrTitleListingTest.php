<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleListing;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sonarr and Radarr list a title's item at the folder the item's own path names, and Lidarr an
 * album at the folder of its track files, each read by the id the title's row stores.
 */
final class ServarrTitleListingTest extends TestCase
{
    private const string OLD = '/local/ANIME/Show (2009)';
    private const string NEW = '/local/ANIME-DUB/Show Renamed (2009)';

    /** @return iterable<string, array{string, int, string, bool}> */
    public static function itemCases(): iterable
    {
        yield 'Sonarr lists the series at the new folder' => ['sonarr', 200, '/remote/ANIME-DUB/Show Renamed (2009)', true];
        yield 'Radarr lists the movie at the new folder' => ['radarr', 200, '/remote/ANIME-DUB/Show Renamed (2009)', true];
        yield 'the item sits at another folder' => ['sonarr', 200, '/remote/ANIME/Show (2009)', false];
        yield 'the service no longer holds the item' => ['sonarr', 404, '', false];
    }

    #[DataProvider('itemCases')]
    public function testSonarrAndRadarrAnswerWithTheItemTheRowNames(string $type, int $status, string $path, bool $listed): void
    {
        $http = $this->createMock(HttpClient::class);
        $asked = [];
        $http->expects(self::exactly($status === 404 ? 2 : 1))->method('get')
            ->willReturnCallback(static function (string $url) use (&$asked, $type, $path, $status): array {
                $asked[] = $url;

                return str_ends_with($url, '/system/status')
                    ? self::response((string) json_encode(['appName' => ucfirst($type)]))
                    : self::response((string) json_encode(['id' => 57, 'path' => $path]), $status);
            });

        $answer = $this->listing($type, $http, ['id' => 9, 'connection_id' => 7, 'servarr_title_id' => 57, 'servarr_artist_id' => null])
            ->listsTitleAt(self::OLD, self::NEW);

        self::assertTrue($answer->isSuccess());
        self::assertSame($listed, $answer->getValue());
        self::assertSame(self::context($type)->getApiPrefix() . '/' . self::context($type)->getEndpoint() . '/57', $asked[0]);
    }

    public function testAnUnansweredReadIsAFailureAndNoAnswer(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'timed out']);

        $answer = $this->listing('sonarr', $http, ['id' => 9, 'connection_id' => 7, 'servarr_title_id' => 57, 'servarr_artist_id' => null])
            ->listsTitleAt(self::OLD, self::NEW);

        self::assertTrue($answer->isFailure());
        $answer->log(new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    /** A row of another connection, or none, names no item of this one, so nothing is asked. */
    public function testATitleWithNoRowOfTheServingConnectionIsNotListed(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');

        foreach ([null, ['id' => 9, 'connection_id' => 8, 'servarr_title_id' => 57, 'servarr_artist_id' => null]] as $row) {
            $answer = $this->listing('sonarr', $http, $row)->listsTitleAt(self::OLD, self::NEW);
            self::assertTrue($answer->isSuccess());
            self::assertFalse($answer->getValue());
        }
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function albumCases(): iterable
    {
        yield 'a track file in the new folder' => ['/remote/ANIME-DUB/Show Renamed (2009)/01 Song.flac', 57, true];
        yield 'a track file in a disc folder of the new folder' => ['/remote/ANIME-DUB/Show Renamed (2009)/CD1/01 Song.flac', 57, true];
        yield 'another album\'s file in the new folder' => ['/remote/ANIME-DUB/Show Renamed (2009)/01 Song.flac', 58, false];
        yield 'the album\'s file in the old folder' => ['/remote/ANIME/Show (2009)/01 Song.flac', 57, false];
    }

    #[DataProvider('albumCases')]
    public function testLidarrListsAnAlbumAtTheFolderOfItsTrackFiles(string $filePath, int $albumId, bool $listed): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')
            ->with('http://service/api/v1/trackfile?artistId=12', self::anything())
            ->willReturn(self::response((string) json_encode([['id' => 1, 'albumId' => $albumId, 'artistId' => 12, 'path' => $filePath]])));

        $answer = $this->listing('lidarr', $http, ['id' => 9, 'connection_id' => 7, 'servarr_title_id' => 57, 'servarr_artist_id' => 12])
            ->listsTitleAt(self::OLD, self::NEW);

        self::assertTrue($answer->isSuccess());
        self::assertSame($listed, $answer->getValue());
    }

    /** @param array{id: int, connection_id: int, servarr_title_id: int, servarr_artist_id: ?int}|null $row */
    private function listing(string $type, HttpClient $http, ?array $row): ServarrTitleListing
    {
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn(self::context($type));
        $contexts->method('coveredLibraryPaths')->willReturn(['/local/ANIME', '/local/ANIME-DUB']);
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::once())->method('findTitleByPath')->with(self::OLD, 7)
            ->willReturn($row === null ? Result::success('No title.') : Result::successWithArray($row + ['foreign_album_id' => null]));
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();

        return new ServarrTitleListing(
            $contexts,
            $satellites,
            new ServarrItemClient($logger, $http, $failures),
            new LidarrTrackFileClient($logger, $http, $failures),
            new ResultHandler($logger),
            self::createStub(ServarrTitleResolver::class),
        );
    }

    /**
     * Whether Sonarr holds a series now is read through the resolver, which finds a series it took
     * up again by the folder's name, and never sends the folder a moved title owes. A series it has
     * not matched is not held, and a request it did not answer is a failure.
     */
    public function testWhetherSonarrHoldsASeriesIsAskedWithoutSendingItAnything(): void
    {
        $answer = fn(Result $found): Result => $this->holding($found)->holdsTitle(self::NEW);

        self::assertTrue($answer(Result::successWithArray(['id' => 7, 'path' => '/remote/Show']))->getValue());
        self::assertFalse($answer(Result::noOp('Main has not matched "Show" yet.')->withFailureReason(MediaManagerNoItemReason::NotMatched))->getValue());
        self::assertFalse($answer(Result::invalidArgumentFailure('No id in the folder name.'))->getValue());
        self::assertTrue($answer(Result::commandFailure('Main did not answer.'))->isFailure());
    }

    /** @param Result<array<string, mixed>> $found */
    private function holding(Result $found): ServarrTitleListing
    {
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn(self::context('sonarr'));
        $resolver = $this->createMock(ServarrTitleResolver::class);
        $resolver->expects(self::once())->method('resolve')->with(self::anything(), self::NEW, false)->willReturn($found);
        $logger = self::createStub(LoggerInterface::class);
        $http = self::createStub(HttpClient::class);
        $failures = new ServarrFetchFailureTracker();

        return new ServarrTitleListing($contexts, self::createStub(MediaManagerSatelliteRepository::class), new ServarrItemClient($logger, $http, $failures), new LidarrTrackFileClient($logger, $http, $failures), new ResultHandler($logger), $resolver);
    }

    private static function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, self::NEW, 'http://service', 'key', 7, 'Main', [
            ['remote' => '/remote', 'local' => '/local'],
        ]);
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string} */
    private static function response(string $body, int $status = 200): array
    {
        return ['ok' => $status === 200, 'status' => $status, 'body' => $body, 'error' => null];
    }
}
