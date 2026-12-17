<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives PlexApiClient's public endpoints over a mocked HttpClient. Every method
 * funnels through the private getContainer(), so these tests pin: the URL/header
 * assembly (token as a header, base-url trimming, pagination, and which routes may
 * carry the checkFiles/includeMarkers query at all),
 * the MediaContainer unwrap + list extraction, and each failure branch mapped to
 * its Result subtype. Only the HTTP boundary is injected.
 */
final class PlexApiClientTest extends TestCase
{
    private ?string $requestedUrl = null;
    /** @var array<array-key, mixed> */
    private array $requestedHeaders = [];
    /** @var array<array-key, mixed> */
    private array $requestedOptions = [];

    /**
     * @param array{status?: int, body?: string, error?: ?string} $response
     * @return HttpClient&MockObject
     */
    private function client(array $response): HttpClient
    {
        $full = [
            'ok'     => true,
            'status' => $response['status'] ?? 200,
            'body'   => $response['body'] ?? '',
            'error'  => $response['error'] ?? null,
            'errno'  => $response['errno'] ?? 0,
        ];

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(
            function (string $url, array $headers = [], array $options = []) use ($full): array {
                $this->requestedUrl = $url;
                $this->requestedHeaders = $headers;
                $this->requestedOptions = $options;
                return $full;
            },
        );

        return $client;
    }

    /** Every part of every session is listed, a paused one included, in the shape measured on Plex 2026-10-28. */
    public function testPlayingFilesListEveryPartOfEverySession(): void
    {
        $plex = new PlexApiClient(self::createStub(LoggerInterface::class), $this->client(['body' => $this->containerBody([
            'size'     => 2,
            'Metadata' => [
                ['type' => 'episode', 'Player' => ['state' => 'playing'], 'Media' => [['Part' => [['file' => '/media/Series/Show/S01E01.mkv']]]]],
                ['type' => 'movie', 'Player' => ['state' => 'paused'], 'Media' => [['Part' => [['file' => '/media/Movies/Film/cd1.mkv'], ['file' => '/media/Movies/Film/cd2.mkv']]]]],
                ['type' => 'track', 'Media' => [['Part' => [['file' => '']]]]],
            ],
        ])]));

        $result = $plex->getPlayingFiles('http://plex:32400', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/Series/Show/S01E01.mkv', '/media/Movies/Film/cd1.mkv', '/media/Movies/Film/cd2.mkv'], $result->getValue());
        self::assertSame('http://plex:32400/status/sessions', $this->requestedUrl);
    }

    /** The playback check counts a silent server as playing nothing, so its read waits briefly and fails quietly. */
    public function testASessionReadWaitsBrieflyAndFailsAtDebug(): void
    {
        $plex = new PlexApiClient(self::createStub(LoggerInterface::class), $this->client(['body' => '', 'error' => 'Connection refused']));

        $result = $plex->getPlayingFiles('http://plex:32400', 'token');

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame(SettingsRegistry::FILE_USE_PLAYBACK_CONNECT_TIMEOUT_SECONDS, $this->requestedOptions['connect_timeout'] ?? null);
        self::assertSame(SettingsRegistry::FILE_USE_PLAYBACK_FETCH_TIMEOUT_SECONDS, $this->requestedOptions['timeout'] ?? null);
    }

    public function testOtherReadsKeepTheClientsTimeouts(): void
    {
        $plex = $this->make($this->client(['body' => $this->containerBody(['machineIdentifier' => 'id'])]));

        $result = $plex->getIdentity('http://plex:32400', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS, $this->requestedOptions['timeout'] ?? null);
    }

    public function testNoSessionsIsAnEmptyList(): void
    {
        $plex = new PlexApiClient(self::createStub(LoggerInterface::class), $this->client(['body' => $this->containerBody(['size' => 0])]));

        $result = $plex->getPlayingFiles('http://plex:32400', 'token');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    /** @param array<string, mixed> $container */
    private function containerBody(array $container): string
    {
        return json_encode(['MediaContainer' => $container], JSON_THROW_ON_ERROR);
    }

    private function make(HttpClient $client): PlexApiClient
    {
        return new PlexApiClient(self::createStub(LoggerInterface::class), $client);
    }

    /** A section's items updated after a moment are asked for by type, with a start so Plex reports the total. */
    public function testItemsUpdatedSinceAMomentAreListedWithTheirTotal(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody([
            'size' => 1, 'totalSize' => 3, 'Metadata' => [['ratingKey' => '9', 'updatedAt' => 1795245000]],
        ])]));

        $result = $sut->getSectionItemsUpdatedSince('http://plex:32400', 'token', '2', 4, 1795244400, 500, 500);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['items' => [['ratingKey' => '9', 'updatedAt' => 1795245000]], 'total' => 3], $result->getValue());
        self::assertSame('http://plex:32400/library/sections/2/all?type=4&updatedAt%3E%3E=1795244400&X-Plex-Container-Start=500&X-Plex-Container-Size=500', $this->requestedUrl);
    }

    /** The question by addedAt is the question by updatedAt with the other field, so it pages the same way. */
    public function testGetSectionItemsAddedSinceAsksForWhatWasAddedAfterTheMoment(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody([
            'size' => 1, 'totalSize' => 3, 'Metadata' => [['ratingKey' => '9', 'addedAt' => 1795245000]],
        ])]));

        $result = $sut->getSectionItemsAddedSince('http://plex:32400', 'token', '2', 4, 1795244400, 500, 500);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['items' => [['ratingKey' => '9', 'addedAt' => 1795245000]], 'total' => 3], $result->getValue());
        self::assertSame('http://plex:32400/library/sections/2/all?type=4&addedAt%3E%3E=1795244400&X-Plex-Container-Start=500&X-Plex-Container-Size=500', $this->requestedUrl);
    }

    public function testGetIdentityRequestsIdentityPathAndReturnsMachineIdentifier(): void
    {
        $body = $this->containerBody(['machineIdentifier' => 'server-machine-id']);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getIdentity('http://plex:32400/', 'tok');

        self::assertTrue($result->isSuccess());
        self::assertSame('http://plex:32400/identity', $this->requestedUrl);
        self::assertSame('server-machine-id', $result->getValue());
    }

    /** The label catalog trims IDs and refuses whitespace-only identities. */
    public function testLabelCatalogTrimsIdsAndRejectsMissingIds(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Directory' => [
            ['id' => ' 1 ', 'tag' => ' First '], ['id' => ' ', 'tag' => 'Missing'],
        ]])]));
        $result = $sut->getLabelCatalog('https://plex.invalid', 'tok');
        self::assertTrue($result->isSuccess());
        self::assertSame([['key' => '1', 'title' => 'First']], $result->getValue());
    }

    /** Refresh requests retain bounded connection and fetch timeouts while following redirects. */
    public function testRefreshUsesBothTimeoutsAndFollowsRedirects(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with(
            'https://plex.invalid/library/sections/1/refresh?path=%2Fmedia',
            ['Accept: application/json', 'X-Plex-Token: tok'],
            ['connect_timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS, 'follow_location' => true, 'log_failure' => false],
        )->willReturn(['ok' => true, 'status' => 200, 'body' => '', 'error' => null]);
        self::assertTrue($this->make($http)->refreshSectionPath('https://plex.invalid', 'tok', '1', '/media')->isSuccess());
    }

    public function testGetIdentityRejectsResponseWithoutMachineIdentifier(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody([])]));

        $result = $sut->getIdentity('http://plex:32400', 'tok');

        self::assertTrue($result->isRuntimeFailure());
    }

    // getSections

    public function testGetSectionsRequestsSectionsPathWithTokenHeaderAndExtractsDirectories(): void
    {
        $body = $this->containerBody(['Directory' => [['key' => '1'], ['key' => '2'], 'junk']]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getSections('http://plex:32400/', 'tok');

        self::assertTrue($result->isSuccess());
        // Base-url trailing slash trimmed; only array elements kept.
        self::assertSame('http://plex:32400/library/sections', $this->requestedUrl);
        self::assertContains('Accept: application/json', $this->requestedHeaders);
        self::assertContains('X-Plex-Token: tok', $this->requestedHeaders);
        self::assertSame([['key' => '1'], ['key' => '2']], $result->getValue());
    }

    /** The server-wide label list, shaped as Plex 1.43 answered it on the reference server. */
    public function testGetLabelCatalogReadsEveryLabelOfTheServerInOneRequest(): void
    {
        $body = $this->containerBody(['size' => 3, 'Directory' => [
            ['id' => 972615, 'filter' => 'label=972615', 'tag' => 'Trending Movies', 'tagType' => 11],
            ['id' => 26271, 'tag' => ' ClaudeKeyTest ', 'tagType' => 11],
            ['id' => 5, 'tag' => '', 'tagType' => 11],
        ]]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getLabelCatalog('http://plex:32400/', 'tok');

        self::assertTrue($result->isSuccess());
        self::assertSame('http://plex:32400/library/tags?type=11', $this->requestedUrl);
        self::assertSame(
            [['key' => '972615', 'title' => 'Trending Movies'], ['key' => '26271', 'title' => 'ClaudeKeyTest']],
            $result->getValue(),
        );
    }

    /**
     * The albums of a section that carry any of the labels are asked for with Plex's comma list,
     * a hundred label keys to a request, and each album is named once.
     */
    public function testLabeledAlbumKeysAskByLabelInChunksAndNameEachAlbumOnce(): void
    {
        $urls = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use (&$urls): array {
            $urls[] = $url;

            return ['ok' => true, 'status' => 200, 'error' => null, 'body' => $this->containerBody(['Metadata' => [['ratingKey' => '3910'], ['ratingKey' => '0']]])];
        });
        $keys = array_map(strval(...), range(1, SettingsRegistry::PLEX_LABEL_FILTER_KEYS_PER_REQUEST + 1));

        $result = $this->make($http)->getLabeledAlbumKeys('http://plex:32400/', 'tok', '3', $keys);

        self::assertTrue($result->isSuccess());
        self::assertSame([3910], $result->getValue());
        self::assertSame([
            'http://plex:32400/library/sections/3/all?type=9&label=' . implode(',', array_slice($keys, 0, SettingsRegistry::PLEX_LABEL_FILTER_KEYS_PER_REQUEST)),
            'http://plex:32400/library/sections/3/all?type=9&label=' . (SettingsRegistry::PLEX_LABEL_FILTER_KEYS_PER_REQUEST + 1),
        ], $urls);
    }

    public function testRefreshSectionPathSendsAPathScopedRequest(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->with(
            'http://plex:32400/library/sections/tv%20one/refresh?path=%2Fsrv%2Ftv%2FShow',
            self::callback(static fn(array $headers): bool => in_array('X-Plex-Token: tok', $headers, true)),
            self::callback(static fn(array $options): bool => ($options['timeout'] ?? 0) > 0),
        )->willReturn(['body' => '', 'status' => 200, 'error' => '']);

        $result = $this->make($http)->refreshSectionPath(
            'http://plex:32400/',
            'tok',
            'tv one',
            '/srv/tv/Show',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A scan of a folder is never forced, because Plex refreshes every item of the section for
     * `force=1` with a path, so the method takes no way to ask for it.
     */
    public function testAScanOfASectionPathCanNeverBeForced(): void
    {
        $sut = $this->make($this->client(['status' => 200]));

        self::assertTrue($sut->refreshSectionPath('http://plex:32400', 'tok', '1', '/srv/tv')->isSuccess());
        self::assertSame('http://plex:32400/library/sections/1/refresh?path=%2Fsrv%2Ftv', $this->requestedUrl);
        self::assertSame(
            ['baseUrl', 'token', 'sectionKey', 'serverPath'],
            array_map(static fn(\ReflectionParameter $parameter): string => $parameter->getName(), (new \ReflectionMethod(PlexApiClient::class, 'refreshSectionPath'))->getParameters()),
        );
    }

    /** A whole section is asked for with no path and no force, which would refresh every item. */
    public function testARefreshOfAWholeSectionNamesNoPath(): void
    {
        $sut = $this->make($this->client(['status' => 200]));

        self::assertTrue($sut->refreshSection('http://plex:32400/', 'tok', 'tv one')->isSuccess());
        self::assertSame('http://plex:32400/library/sections/tv%20one/refresh', $this->requestedUrl);
        self::assertTrue($this->make($this->client(['status' => 500]))->refreshSection('http://plex:32400', 'tok', '1')->isFailure());
        self::assertTrue($this->make($this->client(['status' => 200]))->refreshSection('http://plex:32400', ' ', '1')->isInvalidArgumentFailure());
    }

    public function testRefreshSectionPathMapsANonSuccessStatusToFailure(): void
    {
        $result = $this->make($this->client(['status' => 500]))
            ->refreshSectionPath('http://plex:32400', 'tok', '1', '/srv/tv');

        self::assertTrue($result->isFailure());
    }

    // getSectionItems

    public function testGetSectionItemsBuildsPaginatedUrlAndReturnsItemsAndTotal(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 10]], 'totalSize' => 42]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', 'lib 5', 4, 20, 50);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'http://plex:32400/library/sections/lib%205/all?type=4&includeGuids=1&X-Plex-Container-Start=20&X-Plex-Container-Size=50',
            $this->requestedUrl,
        );
        self::assertSame(['items' => [['ratingKey' => 10]], 'total' => 42], $result->getValue());
    }

    /**
     * The listing route silently ignores `checkFiles=1`. Verified live against Plex
     * 1.43.3, where `Part.exists`/`Part.accessible` stayed absent with the flag set.
     * Sending it only bought server-side work, so this route must never carry it; the
     * flag belongs to {@see PlexApiClient::getMetadataBatch()}, which honors it.
     */
    public function testGetSectionItemsNeverSendsCheckFilesBecauseTheListingRouteIgnoresIt(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', '1', 1, 0, 10);

        self::assertTrue($result->isSuccess());
        self::assertStringNotContainsString('checkFiles', (string) $this->requestedUrl);
    }

    public function testGetSectionItemsClampsNegativeStartAndZeroSize(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', '1', 2, -5, 0);
        self::assertTrue($result->isSuccess());

        // start clamped to 0, size clamped to 1.
        self::assertSame(
            'http://plex:32400/library/sections/1/all?type=2&includeGuids=1&X-Plex-Container-Start=0&X-Plex-Container-Size=1',
            $this->requestedUrl,
        );
    }

    /** `size` counts the page alone, so a page with no `totalSize` has no total. */
    public function testGetSectionItemsHasNoTotalWhenTotalSizeMissing(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1]], 'size' => 7]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', '1', 2, 0, 10);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue()['total']);
    }

    /** The offset Plex answered at travels with the page, so the pager can hold it against the one it asked for. */
    public function testAPageCarriesTheOffsetPlexAnsweredAt(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1]], 'totalSize' => 9, 'offset' => 300]);
        $sut = $this->make($this->client(['body' => $body]));

        self::assertSame(['items' => [['ratingKey' => 1]], 'total' => 9, 'offset' => 300], $sut->getSectionItems('http://plex:32400', 'tok', '1', 2, 300, 300)->getValue());
        self::assertSame(300, $sut->getAllLeaves('http://plex:32400', 'tok', 5, 300, 300)->getValue()['offset'] ?? null);
    }

    public function testGetSectionItemsMapsContainerFailureToRuntimeFailure(): void
    {
        // Non-2xx from a section listing must surface as a runtime failure.
        $sut = $this->make($this->client(['status' => 503, 'body' => 'x']));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', '1', 2, 0, 10);

        self::assertTrue($result->isRuntimeFailure());
    }

    // getMetadata

    public function testGetMetadataReturnsFirstItemAndAppendsMarkersQuery(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 99, 'title' => 'A']]]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getMetadata('http://plex:32400', 'tok', 99, includeMarkers: true);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://plex:32400/library/metadata/99?includeGuids=1&includeMarkers=1', $this->requestedUrl);
        self::assertSame(['ratingKey' => 99, 'title' => 'A'], $result->getValue());
    }

    public function testGetMetadataReturnsNullValueWhenNoItems(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getMetadata('http://plex:32400', 'tok', 99);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    /** A missing rating key logs once at Debug after the server identity is verified. */
    public function testSingleItemNotFoundOnAPlexServerIsGoneAtDebug(): void
    {
        $http = $this->createMock(HttpClient::class);
        $urls = [];
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(
            function (string $url) use (&$urls): array {
                $urls[] = $url;
                return ['status' => count($urls) === 1 ? 404 : 200, 'body' => count($urls) === 1
                    ? '<html><title>Not Found</title></html>'
                    : $this->containerBody(['machineIdentifier' => 'plex-server']), 'error' => null];
            },
        );
        $logger = new SpyLogger();
        $result = (new PlexApiClient($logger, $http))->getMetadata('https://plex.invalid', 'token', 99);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame(['https://plex.invalid/library/metadata/99?includeGuids=1', 'https://plex.invalid/identity'], $urls);
        $result->log(new ResultHandler($logger));
        self::assertCount(1, $logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A wrong base path or a response from another server cannot prove an item is gone.
     * @param array{status: int, body: string, error: ?string} $identity
     */
    #[DataProvider('invalidPlexIdentityResponses')]
    public function testNotFoundAtAMisconfiguredAddressRemainsAFailure(array $identity): void
    {
        $http = $this->createMock(HttpClient::class);
        $urls = [];
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(
            static function (string $url) use (&$urls, $identity): array {
                $urls[] = $url;
                return count($urls) === 1 ? ['status' => 404, 'body' => '<html>Not Found</html>', 'error' => null] : $identity;
            },
        );
        $result = $this->make($http)->getMetadata('https://plex.invalid/wrong-path', 'token', 99);

        self::assertTrue($result->isFailure());
        self::assertSame(['https://plex.invalid/wrong-path/library/metadata/99?includeGuids=1', 'https://plex.invalid/wrong-path/identity'], $urls);
    }

    /** @return iterable<string, array{array{status: int, body: string, error: ?string}}> */
    public static function invalidPlexIdentityResponses(): iterable
    {
        yield 'wrong base path' => [['status' => 404, 'body' => '<html>Not Found</html>', 'error' => null]];
        yield 'unrelated web page' => [['status' => 200, 'body' => '<html>Home</html>', 'error' => null]];
        yield 'JSON without Plex identity' => [['status' => 200, 'body' => '{"MediaContainer":{}}', 'error' => null]];
        yield 'unauthorized' => [['status' => 401, 'body' => 'Unauthorized', 'error' => null]];
        yield 'timeout' => [['status' => 0, 'body' => '', 'error' => 'Operation timed out']];
    }

    /**
     * Transport and response failures retain their existing severity and subtype.
     * @param array{status: int, body: string, error: ?string} $response
     */
    #[DataProvider('failedMetadataResponses')]
    public function testOtherMetadataFailuresKeepTheirSubtypeAndLevel(array $response, ResultSubtype $subtype, LogLevel $level): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn($response);
        $result = $this->make($http)->getMetadata('https://plex.invalid', 'token', 99);

        self::assertTrue($result->isFailure());
        self::assertSame([$subtype, $level], [$result->getSubtype(), $result->getLogLevel()]);
    }

    /** @return iterable<string, array{array{status: int, body: string, error: ?string}, ResultSubtype, LogLevel}> */
    public static function failedMetadataResponses(): iterable
    {
        yield 'unauthorized' => [['status' => 401, 'body' => 'Unauthorized', 'error' => null], ResultSubtype::RuntimeFailure, LogLevel::Warning];
        yield 'server error' => [['status' => 500, 'body' => 'Server error', 'error' => null], ResultSubtype::RuntimeFailure, LogLevel::Warning];
        yield 'timeout' => [['status' => 0, 'body' => '', 'error' => 'Operation timed out'], ResultSubtype::RuntimeFailure, LogLevel::Warning];
        yield 'empty response' => [['status' => 200, 'body' => '', 'error' => null], ResultSubtype::RuntimeFailure, LogLevel::Warning];
        yield 'empty not found response' => [['status' => 404, 'body' => '', 'error' => null], ResultSubtype::RuntimeFailure, LogLevel::Warning];
        yield 'bad JSON' => [['status' => 200, 'body' => '{', 'error' => null], ResultSubtype::InvalidJsonFailure, LogLevel::Error];
    }

    /**
     * A batch or listing endpoint cannot infer a gone title from a 404. The leaves listing is a
     * page of a walk, so its 404 is a refusal the walk does not ask for again, an invalid
     * argument failure, and still never the file not found failure that names a gone title.
     * @param 'batch'|'children'|'leaves' $route
     */
    #[DataProvider('notFoundListingRoutes')]
    public function testBatchAndListingRoutesStillFailOnNotFound(string $route): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('get')->willReturn(['status' => 404, 'body' => 'Not Found', 'error' => null]);
        $client = $this->make($http);
        $result = match ($route) {
            'batch' => $client->getMetadataBatch('https://plex.invalid', 'token', [99]),
            'children' => $client->getChildren('https://plex.invalid', 'token', 99),
            'leaves' => $client->getAllLeaves('https://plex.invalid', 'token', 99, 0, 10),
        };

        self::assertTrue($result->isFailure());
        self::assertFalse($result->isFileNotFoundFailure());
        self::assertSame(
            [$route === 'leaves' ? ResultSubtype::InvalidArgumentFailure : ResultSubtype::RuntimeFailure, LogLevel::Warning],
            [$result->getSubtype(), $result->getLogLevel()],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function notFoundListingRoutes(): iterable
    {
        yield 'single-key batch' => ['batch'];
        yield 'children' => ['children'];
        yield 'all leaves' => ['leaves'];
    }

    // getMetadataBatch

    public function testGetMetadataBatchRequestsCommaJoinedKeysAndMapsByRatingKey(): void
    {
        $body = $this->containerBody(['Metadata' => [
            ['ratingKey' => 99, 'Producer' => [['tag' => 'P1']]],
            ['ratingKey' => 100, 'title' => 'B'],
            'junk',
        ]]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getMetadataBatch('http://plex:32400/', 'tok', [99, 100]);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://plex:32400/library/metadata/99,100?includeGuids=1', $this->requestedUrl);
        // Keyed by each item's own ratingKey, not by response order.
        self::assertSame([['tag' => 'P1']], $result->getValue()[99]['Producer']);
        self::assertSame('B', $result->getValue()[100]['title']);
    }

    /**
     * The batch metadata route is the ONE shape that honors both flags. Verified live
     * against Plex 1.43.3 (10/10 parts came back with `exists`/`accessible` under
     * `checkFiles=1`; 8/8 episodes carried `Marker[]` under `includeMarkers=1`, and 0/8
     * without it). Every blank-column fix depends on them actually reaching the URL.
     */
    public function testGetMetadataBatchAppendsCheckFilesAndIncludeMarkersWhenAsked(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getMetadataBatch('http://plex:32400', 'tok', [7], true, true);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'http://plex:32400/library/metadata/7?includeGuids=1&checkFiles=1&includeMarkers=1',
            $this->requestedUrl,
        );
    }

    /** A show's episode order is one of its preferences, which only this parameter answers. */
    public function testThePreferencesAreAskedForOnlyWhenWanted(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        self::assertTrue($sut->getMetadataBatch('http://plex:32400', 'tok', [7, 8], false, false, true)->isSuccess());
        self::assertSame('http://plex:32400/library/metadata/7,8?includeGuids=1&includePreferences=1', $this->requestedUrl);
        self::assertTrue($sut->getMetadata('http://plex:32400', 'tok', 7, includePreferences: true)->isSuccess());
        self::assertSame('http://plex:32400/library/metadata/7?includeGuids=1&includePreferences=1', $this->requestedUrl);
    }

    public function testGetMetadataBatchOmitsBothFlagsByDefault(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getMetadataBatch('http://plex:32400', 'tok', [7]);

        self::assertTrue($result->isSuccess());
        self::assertSame('http://plex:32400/library/metadata/7?includeGuids=1', $this->requestedUrl);
    }

    public function testGetMetadataBatchShortCircuitsOnEmptyKeysWithNoHttp(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::never())->method('get');
        $sut = $this->make($client);

        $result = $sut->getMetadataBatch('http://plex:32400', 'tok', [0, -1]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    // getChildren

    public function testGetChildrenRequestsChildrenPathAndExtractsMetadata(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1], ['ratingKey' => 2]]]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getChildren('http://plex:32400', 'tok', 5);

        self::assertSame('http://plex:32400/library/metadata/5/children', $this->requestedUrl);
        self::assertTrue($result->isSuccess());
        self::assertSame([['ratingKey' => 1], ['ratingKey' => 2]], $result->getValue());
    }

    // getContainer failure branches (exercised via public methods)

    public function testMissingTokenIsInvalidArgumentFailureWithoutHttp(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('get');
        $sut = $this->make($client);

        $result = $sut->getSections('http://plex:32400', '   ');

        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testEmptyBodyIsRuntimeFailure(): void
    {
        $sut = $this->make($this->client(['body' => '']));

        self::assertTrue($sut->getSections('http://plex:32400', 'tok')->isRuntimeFailure());
        self::assertNotContains(
            $sut->getMetadataBatch('http://plex:32400', 'tok', [1])->getFailureReason(),
            [\App\Connections\Registry\ConnectionFailure::TimedOut, \App\Connections\Registry\ConnectionFailure::Silent],
            'an empty answer is not a time limit',
        );
    }

    /** A batch Plex did not answer in time says so, so the caller can ask for it in smaller batches. */
    public function testABatchPlexDidNotAnswerInTimeFailsAsTimedOut(): void
    {
        $sut = $this->make($this->client(['status' => 0, 'body' => '', 'error' => 'Operation timed out after 30000 milliseconds', 'errno' => CURLE_OPERATION_TIMEDOUT]));

        $batch = $sut->getMetadataBatch('http://plex:32400', 'tok', [1, 2], true, true);

        self::assertTrue($batch->isRuntimeFailure());
        self::assertSame(\App\Connections\Registry\ConnectionFailure::TimedOut, $batch->getFailureReason());
    }

    public function testNon2xxStatusIsRuntimeFailure(): void
    {
        // Valid JSON body present. The status gate alone decides failure here.
        $body = $this->containerBody(['Directory' => []]);
        $sut = $this->make($this->client(['status' => 500, 'body' => $body]));

        self::assertTrue($sut->getSections('http://plex:32400', 'tok')->isRuntimeFailure());
    }

    public function testInvalidJsonIsInvalidJsonFailure(): void
    {
        $sut = $this->make($this->client(['body' => '{not json']));

        self::assertTrue($sut->getSections('http://plex:32400', 'tok')->isInvalidJsonFailure());
    }

    public function testMissingMediaContainerIsRuntimeFailure(): void
    {
        $sut = $this->make($this->client(['body' => json_encode(['nope' => 1], JSON_THROW_ON_ERROR)]));

        self::assertTrue($sut->getSections('http://plex:32400', 'tok')->isRuntimeFailure());
    }

    /**
     * 300 is not success. The band is `200 <= status < 300`, and the off-by-one that
     * admits a 300 admits every redirect Plex answers when a reverse proxy in front of it
     * is misconfigured. An HTML login page read as a refreshed section.
     */
    public function testAThreeHundredIsNotASuccessfulRefresh(): void
    {
        $result = $this->make($this->client(['status' => 300]))
            ->refreshSectionPath('http://plex:32400', 'tok', '1', '/srv/tv');

        self::assertTrue($result->isFailure());
    }

    public function testAThreeHundredIsNotASuccessfulContainerFetch(): void
    {
        $body = $this->containerBody(['Directory' => []]);
        $sut = $this->make($this->client(['status' => 300, 'body' => $body]));

        self::assertTrue($sut->getSections('http://plex:32400', 'tok')->isRuntimeFailure());
    }

    /**
     * The refresh route has its own token guard. It does not go through getContainer(),
     * and a token of nothing but whitespace is no token. Sending it produces a 401 the
     * notifier reports as "Plex refused", which reads as a server problem rather than a
     * blank field in the connection editor.
     */
    public function testAWhitespaceTokenIsRefusedByTheRefreshRouteWithoutAnyRequest(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('get');

        $result = $this->make($client)->refreshSectionPath('http://plex:32400', '   ', '1', '/srv/tv');

        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /**
     * A machine identifier of nothing but whitespace is missing, not present. It is the key
     * a stored server identity is matched by, and a blank one matches every server that
     * ever answered this way.
     */
    public function testAWhitespaceMachineIdentifierCountsAsMissing(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['machineIdentifier' => "  \t "])]));

        self::assertTrue($sut->getIdentity('http://plex:32400', 'tok')->isRuntimeFailure());
    }

    /**
     * The batch map is keyed by each item's own `ratingKey`, so an item that carries none is
     * dropped rather than filed under 0, where the next such item would overwrite it and
     * the caller would look up a key nothing put there.
     */
    public function testABatchItemWithoutARatingKeyIsDroppedRatherThanKeyedZero(): void
    {
        $body = $this->containerBody(['Metadata' => [
            ['ratingKey' => 10, 'title' => 'Kept'],
            ['title' => 'No rating key'],
            ['ratingKey' => 0, 'title' => 'Explicit zero'],
        ]]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getMetadataBatch('http://plex:32400', 'tok', [10, 11, 12]);

        self::assertTrue($result->isSuccess());
        self::assertSame([10], array_keys($result->getValue()));
    }

    /**
     * The leaf route pages like a section listing and clamps like one: `X-Plex-Container-Size=0`
     * is a request Plex answers with an empty page, so a member walk driven by it never
     * advances.
     */
    public function testGetAllLeavesClampsNegativeStartAndZeroSize(): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => []])]));

        $result = $sut->getAllLeaves('http://plex:32400', 'tok', 55, -5, 0);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'http://plex:32400/library/metadata/55/allLeaves?includeGuids=1&X-Plex-Container-Start=0&X-Plex-Container-Size=1',
            $this->requestedUrl,
        );
    }

    /**
     * The tracks under a folder are asked for with the folder's path, percent-encoded with its
     * closing separator, as the `file` filter of a track listing, and the answer pages as a
     * section listing does.
     */
    public function testGetSectionTracksUnderFolderAsksForTheFolderPathAndPages(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 2740]], 'size' => 1, 'totalSize' => 46]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getSectionTracksUnderFolder('http://plex:32400', 'tok', '3', '/media/Music/Mike WiLL Made-It/', 300, 300);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'http://plex:32400/library/sections/3/all?type=10&file=%2Fmedia%2FMusic%2FMike%20WiLL%20Made-It%2F&includeGuids=1&X-Plex-Container-Start=300&X-Plex-Container-Size=300',
            $this->requestedUrl,
        );
        self::assertSame(46, $result->getValue()['total']);
        self::assertSame(2740, $result->getValue()['items'][0]['ratingKey'] ?? null);
    }

    /**
     * And the leaf total is the COLLECTION total, taken from `totalSize`. `size` is the
     * page. A walk that reads the page size stops after one round trip and reports the show
     * fully synced.
     */
    public function testGetAllLeavesReportsTheCollectionTotalRatherThanThePageSize(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1]], 'size' => 1, 'totalSize' => 96]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getAllLeaves('http://plex:32400', 'tok', 55, 0, 1);

        self::assertTrue($result->isSuccess());
        self::assertSame(96, $result->getValue()['total']);
    }

    public function testGetAllLeavesHasNoTotalWhenTotalSizeMissing(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1]], 'size' => 7]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getAllLeaves('http://plex:32400', 'tok', 55, 0, 10);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue()['total']);
    }

    /** With no total, only a full page says there may be more. */
    public function testAListingWithNoTotalGoesOnWhilePagesAreFull(): void
    {
        self::assertSame(
            [true, false, false, true, false],
            [
                PlexApiClient::hasMore(null, 300, 300, 300),
                PlexApiClient::hasMore(null, 599, 299, 300),
                PlexApiClient::hasMore(null, 300, 0, 300),
                PlexApiClient::hasMore(938, 600, 300, 300),
                PlexApiClient::hasMore(938, 938, 38, 300),
            ],
        );
    }

    /**
     * The section listing reports the SECTION total, not the page. Its sibling test pins that
     * `size` alone is no total; this pins which of the two wins when both are present, which is
     * the whole of a walk's termination condition.
     */
    public function testGetSectionItemsPrefersTheSectionTotalOverThePageSize(): void
    {
        $body = $this->containerBody(['Metadata' => [['ratingKey' => 1]], 'size' => 300, 'totalSize' => 938]);
        $sut = $this->make($this->client(['body' => $body]));

        $result = $sut->getSectionItems('http://plex:32400', 'tok', '1', 1, 0, 300);

        self::assertTrue($result->isSuccess());
        self::assertSame(938, $result->getValue()['total']);
    }

    /**
     * Token guards reject blank credentials before sending requests.
     * @param 'identity'|'sections'|'refresh'|'metadata'|'children'|'catalog'|'edit' $endpoint
     */
    #[DataProvider('tokenGuardCases')]
    public function testTokenGuardsReturnTheFailureMessage(string $endpoint, string $token): void
    {
        $http = $this->createMock(HttpClient::class);
        if ($endpoint === 'edit') {
            $http->expects(self::never())->method('request');
        } else {
            $http->expects(self::never())->method('get');
        }
        $sut = $this->make($http);

        $result = match ($endpoint) {
            'identity' => $sut->getIdentity('https://plex.invalid', $token),
            'sections' => $sut->getSections('https://plex.invalid', $token),
            'refresh' => $sut->refreshSectionPath('https://plex.invalid', $token, '1', '/media/tv'),
            'metadata' => $sut->getMetadata('https://plex.invalid', $token, 7),
            'children' => $sut->getChildren('https://plex.invalid', $token, 7),
            'catalog' => $sut->getLabelCatalog('https://plex.invalid', $token),
            'edit' => $sut->editSectionLabel('https://plex.invalid', $token, '1', 1, ['7'], 'Watched', false),
        };

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(
            [ResultSubtype::InvalidArgumentFailure, 'Missing Plex token.', LogLevel::Warning, 'PlexApiClient'],
            [$result->getSubtype(), $result->getMessage(), $result->getLogLevel(), $result->getCategory()],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function tokenGuardCases(): iterable
    {
        foreach (['identity', 'sections', 'refresh', 'metadata', 'children', 'catalog', 'edit'] as $endpoint) {
            yield $endpoint . ' empty' => [$endpoint, ''];
            yield $endpoint . ' whitespace' => [$endpoint, " \t\n "];
        }
    }

    public function testMissingIdentityReturnsTheFailureMessage(): void
    {
        $result = $this->make($this->client(['body' => $this->containerBody([])]))
            ->getIdentity('https://plex.invalid', 'test-token');

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(
            [ResultSubtype::RuntimeFailure, 'Missing machineIdentifier in Plex identity response.', LogLevel::Warning, 'PlexApiClient'],
            [$result->getSubtype(), $result->getMessage(), $result->getLogLevel(), $result->getCategory()],
        );
    }

    /** Label edits send an encoded delta and preserve the other labels. */
    #[DataProvider('labelEditCases')]
    public function testLabelEditSendsTheDeltaAndAcceptsAnEmptySuccessBody(bool $remove, int $status): void
    {
        $parameter = $remove ? 'label%5B%5D.tag.tag-' : 'label%5B0%5D.tag.tag';
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->with(
            'PUT',
            'https://plex.invalid/library/sections/tv%2Fone/all?type=4&id=7%2C9&'
                . $parameter . '=Seen+%26+saved&label.locked=1',
            ['Accept: application/json', 'X-Plex-Token: test-token'],
            null,
            [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout' => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ],
        )->willReturn(['status' => $status, 'body' => '', 'error' => null]);

        $result = $this->make($http)->editSectionLabel(
            'https://plex.invalid/',
            'test-token',
            'tv/one',
            4,
            ['7', '9'],
            'Seen & saved',
            $remove,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [($remove ? 'Removed' : 'Added') . ' label on 2 item(s).', LogLevel::Debug, 'PlexApiClient'],
            [$result->getMessage(), $result->getLogLevel(), $result->getCategory()],
        );
    }

    /** @return iterable<string, array{bool, int}> */
    public static function labelEditCases(): iterable
    {
        yield 'add at lower boundary' => [false, 200];
        yield 'remove with no content' => [true, 204];
        yield 'add at upper boundary' => [false, 299];
    }

    /**
     * Empty label edits return before the HTTP boundary.
     * @param list<string> $keys
     */
    #[DataProvider('emptyLabelEditCases')]
    public function testEmptyLabelEditsDoNotSendRequests(array $keys, string $label): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $result = $this->make($http)->editSectionLabel('https://plex.invalid', 'test-token', '1', 1, $keys, $label, false);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['Nothing to label.', LogLevel::Debug, 'PlexApiClient'],
            [$result->getMessage(), $result->getLogLevel(), $result->getCategory()],
        );
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function emptyLabelEditCases(): iterable
    {
        yield 'no keys' => [[], 'Watched'];
        yield 'empty label' => [['7'], ''];
        yield 'whitespace label' => [['7'], " \t\n "];
    }

    /** Label edits reject informational, redirect, and error responses. */
    #[DataProvider('rejectedLabelStatusCases')]
    public function testLabelEditRejectsNonSuccessStatuses(int $status): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['status' => $status, 'body' => '', 'error' => null]);
        $result = $this->make($http)->editSectionLabel('https://plex.invalid', 'test-token', '1', 1, ['7'], 'Watched', false);

        self::assertTrue($result->isRuntimeFailure());
    }

    /** @return iterable<string, array{int}> */
    public static function rejectedLabelStatusCases(): iterable
    {
        yield 'informational boundary' => [199];
        yield 'redirect boundary' => [300];
        yield 'unauthorized' => [401];
        yield 'server error' => [503];
    }

    /** Invalid response shapes retain their failure subtype. */
    #[DataProvider('invalidResponseCases')]
    public function testInvalidResponseShapesAreFailures(string $body, ResultSubtype $subtype): void
    {
        $result = $this->make($this->client(['body' => $body]))->getSections('https://plex.invalid', 'test-token');

        self::assertTrue($result->isFailure());
        self::assertSame($subtype, $result->getSubtype());
    }

    /** @return iterable<string, array{string, ResultSubtype}> */
    public static function invalidResponseCases(): iterable
    {
        yield 'empty body' => ['', ResultSubtype::RuntimeFailure];
        yield 'whitespace body' => [" \t\n ", ResultSubtype::InvalidJsonFailure];
        yield 'malformed JSON' => ['{', ResultSubtype::InvalidJsonFailure];
        yield 'empty XML container' => ['<MediaContainer size="0"/>', ResultSubtype::InvalidJsonFailure];
        yield 'malformed XML' => ['<MediaContainer', ResultSubtype::InvalidJsonFailure];
        yield 'JSON null' => ['null', ResultSubtype::RuntimeFailure];
        yield 'JSON scalar' => ['"container"', ResultSubtype::RuntimeFailure];
        yield 'JSON list' => ['[]', ResultSubtype::RuntimeFailure];
        yield 'null container' => ['{"MediaContainer":null}', ResultSubtype::RuntimeFailure];
        yield 'scalar container' => ['{"MediaContainer":"container"}', ResultSubtype::RuntimeFailure];
    }

    /** Non-array child values produce an empty list. */
    #[DataProvider('nonArrayListCases')]
    public function testNonArrayDirectoriesProduceAnEmptyList(mixed $directory): void
    {
        $result = $this->make($this->client(['body' => $this->containerBody(['Directory' => $directory])]))
            ->getSections('https://plex.invalid', 'test-token');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonArrayListCases(): iterable
    {
        yield 'null' => [null];
        yield 'string' => ['directory'];
        yield 'integer' => [3];
    }

    /** Missing container sizes produce no total for both paginated routes. */
    #[DataProvider('paginatedRoutes')]
    public function testMissingContainerSizesProduceNoTotal(bool $leaves): void
    {
        $sut = $this->make($this->client(['body' => $this->containerBody(['Metadata' => [['ratingKey' => 7]]])]));
        $result = $leaves
            ? $sut->getAllLeaves('https://plex.invalid', 'test-token', 7, 0, 10)
            : $sut->getSectionItems('https://plex.invalid', 'test-token', '1', 1, 0, 10);

        self::assertTrue($result->isSuccess());
        self::assertSame(['items' => [['ratingKey' => 7]], 'total' => null] + ($leaves ? ['section' => ''] : []), $result->getValue());
    }

    /** @return iterable<string, array{bool}> */
    public static function paginatedRoutes(): iterable
    {
        yield 'section' => [false];
        yield 'leaves' => [true];
    }

    /**
     * Paginated and batch routes translate missing-token failures into runtime failures.
     * @param 'section'|'leaves'|'batch' $endpoint
     */
    #[DataProvider('translatedFailureRoutes')]
    public function testTranslatedFailuresPreserveTheMessage(string $endpoint): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');
        $sut = $this->make($http);
        $result = match ($endpoint) {
            'section' => $sut->getSectionItems('https://plex.invalid', '', '1', 1, 0, 10),
            'leaves' => $sut->getAllLeaves('https://plex.invalid', '', 7, 0, 10),
            'batch' => $sut->getMetadataBatch('https://plex.invalid', '', [7]),
        };

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(
            [ResultSubtype::RuntimeFailure, 'Missing Plex token.', LogLevel::Warning],
            [$result->getSubtype(), $result->getMessage(), $result->getLogLevel()],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function translatedFailureRoutes(): iterable
    {
        yield 'section' => ['section'];
        yield 'leaves' => ['leaves'];
        yield 'batch' => ['batch'];
    }
}
