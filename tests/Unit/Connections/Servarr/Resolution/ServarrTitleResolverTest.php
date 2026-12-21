<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Resolution;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Models\MediaManagerOwedPath;
use App\MediaManager\Repositories\MediaManagerOwedPathRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\NoOwedPathSender;

/** Exercises connection identity, current HTTP records and refusal boundaries through the real item client. */
final class ServarrTitleResolverTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function types(): iterable
    {
        yield 'Sonarr' => ['sonarr'];
        yield 'Radarr' => ['radarr'];
    }

    private function context(string $type = 'sonarr'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/local/Title', 'http://service', 'key', 7, 'Main', [
            ['remote' => '/remote', 'local' => '/local'],
        ]);
    }

    /** Answers the title folder one level below `/local`, and nothing for a path no library owns. */
    private static function titlePaths(): TitlePathResolver
    {
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => preg_match('~^/local/[^/]+~', $path, $match) === 1 ? $match[0] : '',
        );
        return $titlePaths;
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string} */
    private static function response(string $body, int $status = 200): array
    {
        return ['ok' => $status === 200, 'status' => $status, 'body' => $body, 'error' => null];
    }

    #[DataProvider('types')]
    public function testStoredIdBypassesTheLookupAndReturnsTheFreshRecord(string $type): void
    {
        $context = $this->context($type);
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::once())->method('findTitleByPath')->with('/local/Title', 7)
            ->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('get')->with('http://service/api/v3/' . $context->getEndpoint() . '/5', ['X-Api-Key: key'])
            ->willReturnOnConsecutiveCalls(self::response('{"id":5,"tags":[1]}'), self::response('{"id":5,"tags":[2],"path":"/remote/Title"}'));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $items->getItem($context, 5);
        $resolver = new ServarrTitleResolver($satellites, self::createStub(ServarrContextProcessor::class), $lookup, $items, self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder($items, self::createStub(ServarrContextProcessor::class), $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        $resolved = $resolver->resolve($context, '/local/Title');

        self::assertTrue($resolved->isSuccess());
        self::assertSame(['id' => 5, 'tags' => [2], 'path' => '/remote/Title'], $resolved->getValue());
        $tags = self::createStub(ServarrTagClient::class);
        $tags->method('getAllTagsMap')->willReturn(['id' => [1 => 'old', 2 => 'current'], 'full' => []]);
        $action = new ServarrTagProcessor($logger, $http, self::createStub(StringUtils::class), $items, $tags);
        $read = $action->getTags($context, 5);
        self::assertNotNull($read, 'The item was read, so its tags are known.');
        self::assertSame([2], array_column($read, 'id'));
    }

    /**
     * A run that renames the title's files read the series a moment ago, so the library scan it sends takes that
     * read. Once the scan is asked for, and once the run is closed, the series is read again.
     */
    #[DataProvider('types')]
    public function testARunThatReadTheTitleAsksForItAgainOnlyAfterItsLibraryScan(string $type): void
    {
        $context = $this->context($type);
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(3))->method('get')->with('http://service/api/v3/' . $context->getEndpoint() . '/5', ['X-Api-Key: key'])
            ->willReturn(self::response('{"id":5,"path":"/remote/Title"}'));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $reads = new ServarrRunTitleReads();
        $resolver = new ServarrTitleResolver($satellites, self::createStub(ServarrContextProcessor::class), self::createStub(ServarrLookupClient::class), $items, self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder($items, self::createStub(ServarrContextProcessor::class), $satellites, new ResultHandler($logger), new NoOwedPathSender()), $reads);
        $reads->open();

        $kept = $resolver->resolve($context, '/local/Title', sendOwedFolder: false);
        self::assertTrue($kept->isSuccess());
        $reads->remember($context, '/local/Title', $kept->getValue());
        $scanned = $resolver->resolve($context, '/local/Title/Season 1/Show S01E01.mkv');
        self::assertSame(['id' => 5, 'path' => '/remote/Title'], $scanned->getValue(), 'the library scan takes the read of the records');
        $reads->forgetTitle('/local/Title');
        self::assertTrue($resolver->resolve($context, '/local/Title')->isSuccess(), 'the step after the library scan asks again');
        $reads->close();
        self::assertTrue($resolver->resolve($context, '/local/Title')->isSuccess(), 'a closed run asks again');
    }

    /** @return iterable<string, array{int, int, ?string, string, bool}> */
    public static function resolutionCases(): iterable
    {
        yield 'another connection is ignored' => [8, 5, '123', '/remote/Title', true];
        yield 'zero stored id is ignored' => [7, 0, '123', '/remote/Title', true];
        yield 'stored 404 falls through' => [7, 5, '123', '/remote/Title', true];
        yield 'wrong mapped path refuses' => [8, 5, '123', '/remote/Other', false];
        yield 'unheld record with no path refuses' => [8, 5, '123', '', false];
        yield 'no id and no token refuses' => [8, 5, null, '', false];
        yield 'stored 404 without a token refuses' => [7, 5, null, '', false];
    }

    #[DataProvider('resolutionCases')]
    public function testFallbacksStayOnTheConnectionAndRequireTheMappedPath(int $connectionId, int $storedId, ?string $token, string $path, bool $success): void
    {
        $context = $this->context();
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => $connectionId, 'servarr_title_id' => $storedId]));
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('extractExternalId')->willReturn($token);
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects($token === null ? self::never() : self::once())->method('findItemId')->willReturn(Result::successWithInt(6));
        $http = $this->createMock(HttpClient::class);
        $requests = [];
        $http->expects(self::exactly(($connectionId === 7 && $storedId > 0 ? 1 : 0) + ($connectionId === 7 && $storedId === 5 ? 1 : 0) + ($token === null ? 0 : 1)))->method('get')
            ->willReturnCallback(static function (string $url) use (&$requests, $path): array {
                if (str_ends_with($url, '/system/status')) {
                    return self::response('{"appName":"Sonarr"}');
                }
                $requests[] = $url;
                return str_ends_with($url, '/5') ? self::response('{}', 404)
                    : self::response(json_encode(['id' => 6, 'path' => $path], JSON_THROW_ON_ERROR));
            });
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $resolver = new ServarrTitleResolver($satellites, $contexts, $lookup, new ServarrItemClient($logger, $http, $failures), self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder(new ServarrItemClient($logger, $http, $failures), $contexts, $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        $resolved = $resolver->resolve($context, '/local/Title');

        self::assertSame($success, $resolved->isSuccess());
        self::assertSame(0, $failures->count());
        if (!$success) {
            self::assertSame($path === ''
                ? NameMark::fromStars('Main has not matched "/local/Title" yet. *Scan & Update* matches it by path, and a path mapping decides whether it can.')
                : 'Sonarr holds series 6 at "' . $path . '", which is another folder than "/local/Title". Nothing is sent to it from this title.', $resolved->getMessage());
            return;
        }
        self::assertSame(6, $resolved->getValue()['id']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function failedReads(): iterable
    {
        yield 'transport' => ['', 0];
        yield 'unauthorized' => ['{}', 401];
        yield 'server failure' => ['{}', 500];
        yield 'malformed JSON' => ['{', 200];
        yield 'list' => ['[]', 200];
        yield 'empty object' => ['{}', 200];
        yield 'wrong id' => ['{"id":99}', 200];
    }

    #[DataProvider('failedReads')]
    public function testOnlyA404CanFallThroughToTheToken(string $body, int $status): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $contexts = $this->createMock(ServarrContextProcessor::class);
        $contexts->expects(self::never())->method('extractExternalId');
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::response($body, $status));
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $resolver = new ServarrTitleResolver($satellites, $contexts, $lookup, new ServarrItemClient($logger, $http, $failures), self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder(new ServarrItemClient($logger, $http, $failures), $contexts, $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        $resolved = $resolver->resolve($this->context(), '/local/Title');
        self::assertTrue($resolved->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DependencyFailure, $resolved->getSubtype());
        self::assertSame(1, $failures->count());
    }

    public function testDatabaseFailureStopsBeforeAnyRequest(): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::databaseFailure('Unavailable'));
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('findItem');
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $logger = self::createStub(LoggerInterface::class);
        $resolver = new ServarrTitleResolver($satellites, self::createStub(ServarrContextProcessor::class), $lookup, $items, self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder($items, self::createStub(ServarrContextProcessor::class), $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        self::assertTrue($resolver->resolve($this->context(), '/local/Title')->isDatabaseFailure());
    }

    /** @return iterable<string, array{bool}> */
    public static function unansweredLookups(): iterable
    {
        yield 'not held' => [false];
        yield 'unanswered' => [true];
    }

    #[DataProvider('unansweredLookups')]
    public function testTokenLookupRefusalIsDistinctFromAnUnansweredRequest(bool $failed): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::success());
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('extractExternalId')->willReturn('123');
        $lookup = self::createStub(ServarrLookupClient::class);
        $lookup->method('findItemId')->willReturn($failed ? Result::runtimeFailure('Main did not answer') : Result::noOp('Unheld'));
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('findItem');
        $resolver = new ServarrTitleResolver($satellites, $contexts, $lookup, $items, self::titlePaths(), self::createStub(ResultHandler::class), new ServarrTitleHolder($items, $contexts, $satellites, self::createStub(ResultHandler::class), new NoOwedPathSender()));

        $resolved = $resolver->resolve($this->context(), '/local/Title');

        self::assertSame($failed, $resolved->isFailure());
        self::assertSame($failed ? 'Main did not answer' : NameMark::fromStars('Main has not matched "/local/Title" yet. *Scan & Update* matches it by path, and a path mapping decides whether it can.'), $resolved->getMessage());
        self::assertSame($failed ? \App\Core\Models\ResultSubtype::RuntimeFailure : null, $resolved->getSubtype());
        self::assertSame(!$failed, $resolved->isNoOp());
    }

    public function testTokenOutsideMappedRootsMakesNoRequest(): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::success());
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('extractExternalId')->willReturn('123');
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('findItem');
        $resolver = new ServarrTitleResolver($satellites, $contexts, $lookup, $items, self::titlePaths(), self::createStub(ResultHandler::class), new ServarrTitleHolder($items, $contexts, $satellites, self::createStub(ResultHandler::class), new NoOwedPathSender()));

        $refused = $resolver->resolve($this->context(), '/unmapped/Title');
        self::assertTrue($refused->isNoOp());
        self::assertSame(MediaManagerNoItemReason::NotMatched, $refused->getFailureReason());
    }

    public function testLidarrAlbumIdsNeverReachTheArtistEndpoint(): void
    {
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::never())->method('findTitleByPath');
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $items = $this->createMock(ServarrItemClient::class);
        $items->expects(self::never())->method('findItem');
        $resolver = new ServarrTitleResolver(
            $satellites,
            self::createStub(ServarrContextProcessor::class),
            $lookup,
            $items,
            self::titlePaths(),
            self::createStub(ResultHandler::class),
            new ServarrTitleHolder($items, self::createStub(ServarrContextProcessor::class), $satellites, self::createStub(ResultHandler::class), new NoOwedPathSender()),
        );

        self::assertTrue($resolver->resolve($this->context('lidarr'), '/local/Title')->isInvalidArgumentFailure());
    }

    /** @return iterable<string, array{string}> */
    public static function pathsInsideTheTitle(): iterable
    {
        yield 'file in a season folder' => ['/local/Show {tvdb-81189}/Season 01/Show - S01E01.mkv'];
        yield 'season folder' => ['/local/Show {tvdb-81189}/Season 01'];
        yield 'title folder' => ['/local/Show {tvdb-81189}'];
    }

    #[DataProvider('pathsInsideTheTitle')]
    public function testAPathInsideTheTitleFindsTheStoredIdOfItsTitleFolder(string $path): void
    {
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::once())->method('findTitleByPath')->with('/local/Show {tvdb-81189}', 7)
            ->willReturn(Result::successWithArray(['id' => 1, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::response('{"id":5,"path":"/remote/Show {tvdb-81189}"}'));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), self::createStub(ServarrLookupClient::class), $items, self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder($items, self::contexts(), $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        $resolved = $resolver->resolve($this->context(), $path);

        self::assertTrue($resolved->isSuccess());
        self::assertSame(5, $resolved->getValue()['id']);
    }

    #[DataProvider('pathsInsideTheTitle')]
    public function testAPathInsideTheTitleReadsTheTokenOfItsTitleFolder(string $path): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::success());
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::once())->method('findItemId')
            ->with(self::callback(static fn(ServarrContext $context): bool => $context->getTitlePath() === '/local/Show {tvdb-81189}'), '81189')
            ->willReturn(Result::successWithInt(6));
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::response('{"id":6,"path":"/remote/Show {tvdb-81189}"}'));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), $lookup, $items, self::titlePaths(), new ResultHandler($logger), new ServarrTitleHolder($items, self::contexts(), $satellites, new ResultHandler($logger), new NoOwedPathSender()));

        $resolved = $resolver->resolve($this->context(), $path);

        self::assertTrue($resolved->isSuccess());
        self::assertSame(6, $resolved->getValue()['id']);
    }

    public function testARefusalNamesTheTitleFolderAndLogsAtInfo(): void
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::success());
        $logger = self::createStub(LoggerInterface::class);
        $resolver = new ServarrTitleResolver(
            $satellites,
            self::contexts(),
            self::createStub(ServarrLookupClient::class),
            new ServarrItemClient($logger, self::createStub(HttpClient::class), new ServarrFetchFailureTracker()),
            self::titlePaths(),
            self::createStub(ResultHandler::class),
            new ServarrTitleHolder(new ServarrItemClient($logger, self::createStub(HttpClient::class), new ServarrFetchFailureTracker()), self::contexts(), $satellites, self::createStub(ResultHandler::class), new NoOwedPathSender()),
        );

        $resolved = $resolver->resolve($this->context(), '/local/Show/Season 01/Show - S01E01.mkv');

        self::assertSame(NameMark::fromStars('Main has not matched "/local/Show" yet. *Scan & Update* matches it by path, and a path mapping decides whether it can.'), $resolved->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $resolved->getLogLevel());
    }

    /**
     * A copy of a series in a second root folder keeps the stored id of the series Sonarr holds
     * at the first. Every action from the copy is refused at info, and no lookup follows.
     */
    #[DataProvider('types')]
    public function testAStoredIdTheServiceHoldsAtAnotherFolderIsRefused(string $type): void
    {
        $context = $this->context($type);
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 2, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $lookup = $this->createMock(ServarrLookupClient::class);
        $lookup->expects(self::never())->method('findItemId');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(self::response('{"id":5,"path":"/remote/ANIME/Show"}'));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $handler = new ResultHandler($logger);
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), $lookup, $items, self::titlePaths(), $handler, new ServarrTitleHolder($items, self::contexts(), $satellites, $handler, new NoOwedPathSender()));

        $resolved = $resolver->resolve($context, '/local/ANIME-DUB/Season 01/Show - S01E01.mkv');

        self::assertTrue($resolved->isNoOp());
        self::assertSame(MediaManagerNoItemReason::HeldAtAnotherFolder, $resolved->getFailureReason());
        self::assertSame(\App\Core\Models\LogLevel::Info, $resolved->getLogLevel());
        self::assertSame(
            sprintf(
                '%s holds %s 5 at "/remote/ANIME/Show", which is another folder than "/local/ANIME-DUB". Nothing is sent to it from this title.',
                $type === 'sonarr' ? 'Sonarr' : 'Radarr',
                $context->getEntityLabel(),
            ),
            $resolved->getMessage(),
        );
    }

    /**
     * The original moved from Show to Moved while Sonarr did not answer, so Sonarr still holds
     * the series at Show. The first write from the original sends the folder it owes, and then
     * writes from the item at its new folder rather than refusing the original as a copy.
     */
    #[DataProvider('types')]
    public function testAnOriginalThatOwesItsFolderSendsItAndResolves(string $type): void
    {
        $context = $this->context($type);
        $endpoint = 'http://service/api/v3/' . $context->getEndpoint() . '/5';
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 2, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $satellites->method('holdsTitleAmongPaths')->willReturn(Result::successWithBool(false));
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with($endpoint)->willReturn(self::response('{"id":5,"path":"/remote/Show","monitored":true}'));
        $http->expects(self::once())->method('put')
            ->with($endpoint . '?moveFiles=false', ['X-Api-Key: key'], ['id' => 5, 'path' => '/remote/Moved', 'monitored' => true])
            ->willReturn(self::response('{"id":5,"path":"/remote/Moved","monitored":true}'));
        $owed = $this->createMock(MediaManagerOwedPathRepository::class);
        $owed->expects(self::once())->method('forItem')->with(7, 5)->willReturn(Result::successWithArray([
            new MediaManagerOwedPath(2, 7, 5, '/local/Show', '/local/Moved', '2026-11-11 10:00:00', null),
        ]));
        $owed->expects(self::once())->method('forget')->with(2, 7)->willReturn(Result::successWithInt(1));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $handler = new ResultHandler($logger);
        $sender = new ServarrOwedPathSender($items, $owed, $satellites, self::contexts(), $logger, $handler);
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), self::createStub(ServarrLookupClient::class), $items, self::titlePaths(), $handler, new ServarrTitleHolder($items, self::contexts(), $satellites, $handler, $sender));

        $resolved = $resolver->resolve($context, '/local/Moved');

        self::assertTrue($resolved->isSuccess(), $resolved->getMessage());
        self::assertSame('/remote/Moved', $resolved->getValue()['path']);
    }

    /**
     * A read that sends no owed folder leaves Sonarr holding the series at Show, so the moved
     * original reads as held at another folder and nothing is PUT.
     */
    #[DataProvider('types')]
    public function testAReadSendsNoOwedFolder(string $type): void
    {
        $context = $this->context($type);
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 2, 'connection_id' => 7, 'servarr_title_id' => 5]));
        $satellites->method('holdsTitleAmongPaths')->willReturn(Result::successWithBool(false));
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(self::response('{"id":5,"path":"/remote/Show","monitored":true}'));
        $http->expects(self::never())->method('put');
        $owed = $this->createMock(MediaManagerOwedPathRepository::class);
        $owed->expects(self::never())->method('forItem');
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $handler = new ResultHandler($logger);
        $sender = new ServarrOwedPathSender($items, $owed, $satellites, self::contexts(), $logger, $handler);
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), self::createStub(ServarrLookupClient::class), $items, self::titlePaths(), $handler, new ServarrTitleHolder($items, self::contexts(), $satellites, $handler, $sender));

        $resolved = $resolver->resolve($context, '/local/Moved', sendOwedFolder: false);

        self::assertTrue($resolved->isNoOp());
        self::assertSame(MediaManagerNoItemReason::HeldAtAnotherFolder, $resolved->getFailureReason());
    }

    /**
     * A copy with no stored id finds the series by the id in its folder name. The refusal names
     * the folder Sonarr holds, because "not matched yet" would send the reader to Scan & Update,
     * which can never match the copy.
     */
    #[DataProvider('types')]
    public function testAFolderTokenTheServiceHoldsAtAnotherFolderNamesThatFolder(string $type): void
    {
        $context = $this->context($type);
        $token = $type === 'sonarr' ? '{tvdb-81189}' : '{tmdb-81189}';
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn(Result::success());
        $lookup = self::createStub(ServarrLookupClient::class);
        $lookup->method('findItemId')->willReturn(Result::successWithInt(5));
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::response(json_encode(['id' => 5, 'path' => '/remote/ANIME/Show ' . $token], JSON_THROW_ON_ERROR)));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $handler = new ResultHandler($logger);
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), $lookup, $items, self::titlePaths(), $handler, new ServarrTitleHolder($items, self::contexts(), $satellites, $handler, new NoOwedPathSender()));

        $resolved = $resolver->resolve($context, '/local/Show ' . $token . '/Season 01/Show - S01E01.mkv');

        self::assertTrue($resolved->isNoOp());
        self::assertSame(MediaManagerNoItemReason::HeldAtAnotherFolder, $resolved->getFailureReason());
        self::assertSame(\App\Core\Models\LogLevel::Info, $resolved->getLogLevel());
        self::assertSame(
            sprintf(
                '%s holds %s 5 at "/remote/ANIME/Show %s", which is another folder than "/local/Show %s". Nothing is sent to it from this title.',
                $type === 'sonarr' ? 'Sonarr' : 'Radarr',
                $context->getEntityLabel(),
                $token,
                $token,
            ),
            $resolved->getMessage(),
        );
    }

    /**
     * A title in another Unicode form of the folder Sonarr holds keeps the stored id only while
     * no title stands at Sonarr's own spelling. Both steps ask the same question.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function spellingCases(): iterable
    {
        yield 'stored id, a title stands at the service spelling' => [true, true];
        yield 'stored id, the copy is the only folder' => [true, false];
        yield 'folder token, a title stands at the service spelling' => [false, true];
        yield 'folder token, the copy is the only folder' => [false, false];
    }

    #[DataProvider('spellingCases')]
    public function testACopyInAnotherUnicodeFormYieldsToTheTitleAtTheServiceSpelling(bool $stored, bool $titleStandsThere): void
    {
        if (\App\Core\Platform\HostPlatform::current() === \App\Core\Platform\HostPlatform::MacOs) {
            self::markTestSkipped('APFS holds one folder for both forms.');
        }
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitleByPath')->willReturn($stored
            ? Result::successWithArray(['id' => 2, 'connection_id' => 7, 'servarr_title_id' => 6])
            : Result::success());
        $satellites->method('holdsTitleAmongPaths')->willReturnCallback(
            static fn(array $paths): Result => Result::successWithBool($titleStandsThere && $paths === ["/local/Pok\u{e9}mon {tvdb-81189}"]),
        );
        $lookup = self::createStub(ServarrLookupClient::class);
        $lookup->method('findItemId')->willReturn(Result::successWithInt(6));
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::response(json_encode(['id' => 6, 'path' => "/remote/Pok\u{e9}mon {tvdb-81189}"], JSON_THROW_ON_ERROR)));
        $logger = self::createStub(LoggerInterface::class);
        $items = new ServarrItemClient($logger, $http, new ServarrFetchFailureTracker());
        $handler = new ResultHandler($logger);
        $resolver = new ServarrTitleResolver($satellites, self::contexts(), $lookup, $items, self::titlePaths(), $handler, new ServarrTitleHolder($items, self::contexts(), $satellites, $handler, new NoOwedPathSender()));

        $resolved = $resolver->resolve($this->context(), "/local/Poke\u{301}mon {tvdb-81189}");

        self::assertSame(!$titleStandsThere, $resolved->isSuccess());
    }

    /** The real folder id reader, whose collaborators the token read never touches. */
    private static function contexts(): ServarrContextProcessor
    {
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('getLibraryPathConnections')->willReturn(Result::successWithArray([]));

        return new ServarrContextProcessor(
            self::createStub(ConnectionRegistry::class),
            self::createStub(LibraryRegistry::class),
            $satellites,
            self::createStub(LoggerInterface::class),
        );
    }
}
