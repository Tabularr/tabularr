<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Drives getPreview()/invalidate() over a mocked HttpClient, observing the exact
 * GET URL assembled from the context (idField + item id), the null-on-error
 * contract, and the per-key in-memory cache behavior.
 */
final class ServarrRenamePreviewClientTest extends TestCase
{
    /** @var list<string> URLs requested, in order. */
    private array $requestedUrls = [];

    /**
     * @param array{ok?: bool, status?: int, body?: string, error?: ?string} $response
     * @return HttpClient&MockObject
     */
    private function recordingClient(array $response): HttpClient
    {
        $full = [
            'ok'     => $response['ok'] ?? true,
            'status' => $response['status'] ?? 200,
            'body'   => $response['body'] ?? '[]',
            'error'  => $response['error'] ?? null,
        ];

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(
            function (string $url) use ($full): array {
                $this->requestedUrls[] = $url;
                return $full;
            },
        );

        return $client;
    }

    private function context(string $type = 'sonarr', string $baseUrl = 'http://host'): ServarrContext
    {
        /** @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType($type), '/titles/Show', $baseUrl, 'api-key');
    }

    public function testGetPreviewBuildsRenameUrlWithSeriesIdFieldForSonarr(): void
    {
        $body = json_encode([['episodeFileId' => 1, 'newPath' => 'a.mkv']], JSON_THROW_ON_ERROR);
        $client = $this->recordingClient(['body' => $body]);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());

        $result = $sut->getPreview($this->context('sonarr'), 123);

        self::assertSame([['episodeFileId' => 1, 'newPath' => 'a.mkv']], $result);
        self::assertSame(['http://host/api/v3/rename?seriesId=123'], $this->requestedUrls);
    }

    public function testGetPreviewUsesMovieIdFieldForRadarr(): void
    {
        $client = $this->recordingClient(['body' => '[]']);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());

        $sut->getPreview($this->context('radarr'), 456);

        self::assertSame(['http://host/api/v3/rename?movieId=456'], $this->requestedUrls);
    }

    public function testGetPreviewReturnsNullOnHttpError(): void
    {
        $client = $this->recordingClient(['ok' => false, 'status' => 500, 'error' => 'down']);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());

        self::assertNull($sut->getPreview($this->context(), 1));
    }

    public function testGetPreviewReturnsEmptyArrayNotNullWhenNothingNeedsRenaming(): void
    {
        $client = $this->recordingClient(['body' => '[]']);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());

        self::assertSame([], $sut->getPreview($this->context(), 1));
    }

    public function testGetPreviewCachesPerItemSoSecondCallSkipsHttp(): void
    {
        $client = $this->recordingClient(['body' => '[]']);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());
        $context = $this->context();

        $sut->getPreview($context, 7);
        $sut->getPreview($context, 7);

        // Second call served from cache. Only one HTTP request.
        self::assertSame(['http://host/api/v3/rename?seriesId=7'], $this->requestedUrls);
    }

    public function testInvalidateForcesARefetchOnNextGetPreview(): void
    {
        $client = $this->recordingClient(['body' => '[]']);
        $sut = new ServarrRenamePreviewClient(self::createStub(LoggerInterface::class), $client, new ServarrFetchFailureTracker());
        $context = $this->context();

        $sut->getPreview($context, 7);
        $sut->invalidate($context, 7);
        $sut->getPreview($context, 7);

        self::assertSame([
            'http://host/api/v3/rename?seriesId=7',
            'http://host/api/v3/rename?seriesId=7',
        ], $this->requestedUrls);
    }
}
