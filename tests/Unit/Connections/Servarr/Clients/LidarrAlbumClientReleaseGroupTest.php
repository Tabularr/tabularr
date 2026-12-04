<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * {@see LidarrAlbumClient::getAlbumsByReleaseGroupIds()}, the request behind the resolver's
 * release group tier.
 *
 * Lidarr 3.1 answers `GET /album?foreignAlbumId=` with a list, empty when it holds no album
 * for the id, and matches the id case-sensitively against its lower-case copy. A failed
 * request is no answer, so its id is absent rather than empty and the failure is counted.
 */
#[AllowMockObjectsWithoutExpectations]
final class LidarrAlbumClientReleaseGroupTest extends TestCase
{
    private HttpClient&MockObject $httpClient;
    private ServarrFetchFailureTracker $fetchFailures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient = $this->createMock(HttpClient::class);
        $this->fetchFailures = new ServarrFetchFailureTracker();
    }

    public function testEachIdIsAskedOnceInLowerCase(): void
    {
        $this->httpClient->expects(self::once())->method('getConcurrent')
            ->with([
                0 => 'http://lidarr/api/v1/album?foreignAlbumId=63fd3f05-7974-455f-8356-68730504a374',
                1 => 'http://lidarr/api/v1/album?foreignAlbumId=7c7d99b0-810a-458d-889c-5a566391a389',
            ], self::anything())
            ->willReturn([
                0 => $this->response('[{"id":154,"artistId":23,"foreignAlbumId":"63fd3f05-7974-455f-8356-68730504a374"}]'),
                1 => $this->response('[]'),
            ]);

        $albums = $this->client()->getAlbumsByReleaseGroupIds($this->context(), [
            '63FD3F05-7974-455F-8356-68730504A374',
            '63fd3f05-7974-455f-8356-68730504a374',
            ' 7c7d99b0-810a-458d-889c-5a566391a389 ',
            '',
        ]);

        self::assertSame([
            '63fd3f05-7974-455f-8356-68730504a374' => [['id' => 154, 'artistId' => 23, 'foreignAlbumId' => '63fd3f05-7974-455f-8356-68730504a374']],
            '7c7d99b0-810a-458d-889c-5a566391a389' => [],
        ], $albums);
        self::assertSame(0, $this->fetchFailures->count());
    }

    public function testAFailedLookupIsAbsentAndCounted(): void
    {
        $this->httpClient->method('getConcurrent')->willReturn([
            0 => $this->response('', ok: false, status: 500),
        ]);

        self::assertSame([], $this->client()->getAlbumsByReleaseGroupIds($this->context(), ['rg-1']));
        self::assertSame(1, $this->fetchFailures->count());
    }

    public function testNoIdSendsNoRequest(): void
    {
        $this->httpClient->expects(self::never())->method('getConcurrent');

        self::assertSame([], $this->client()->getAlbumsByReleaseGroupIds($this->context(), ['', '  ']));
    }

    /** @return array{ok: bool, status: int, body: string, error: null, content_type: string} */
    private function response(string $body, bool $ok = true, int $status = 200): array
    {
        return ['ok' => $ok, 'status' => $status, 'body' => $body, 'error' => null, 'content_type' => 'application/json'];
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/Music', 'http://lidarr', 'api-key');
    }

    private function client(): LidarrAlbumClient
    {
        return new LidarrAlbumClient(new SpyLogger(), $this->httpClient, $this->fetchFailures);
    }
}
