<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a media manager or a media server sends for a picture is untrusted. Each answer the artwork
 * clients ask for is capped in bytes, so a source cannot fill a worker's memory, and a cover is asked
 * for in its own MediaCover folder alone.
 */
final class ArtworkAnswerLimitsTest extends TestCase
{
    /** @var list<array{url: string, options: array<mixed>}> */
    private array $requests = [];

    private function recordingHttp(): HttpClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(
            /**
             * @param list<string> $headers
             * @param array<string, mixed> $options
             */
            function (string $url, array $headers = [], array $options = []): array {
                $this->requests[] = ['url' => $url, 'options' => $options];
                $body = str_contains($url, '/library/metadata/') && !str_contains($url, '/thumb')
                    ? '{"MediaContainer":{"Metadata":[{"thumb":"/library/metadata/7/thumb/99"}]}}'
                    : '';

                return ['ok' => $body !== '', 'status' => $body !== '' ? 200 : 404, 'body' => $body, 'error' => null, 'content_type' => '', 'headers' => []];
            },
        );

        return $http;
    }

    public function testEveryServarrCoverRequestCapsItsAnswer(): void
    {
        (new ServarrCoverClient($this->recordingHttp()))->fetchCover('http://sonarr.test', 'sonarr', '12', 'poster.jpg', 'key');

        self::assertNotSame([], $this->requests);
        $this->assertEveryRequestCapped(SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES);
    }

    public function testEveryJellyfinArtworkRequestCapsItsAnswer(): void
    {
        (new JellyfinFamilyArtworkClient($this->recordingHttp(), new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://jellyfin.test', 'token', 'abc123', 'Primary');

        self::assertCount(1, $this->requests);
        $this->assertEveryRequestCapped(SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES);
    }

    public function testPlexCapsTheItemAndThePicture(): void
    {
        (new PlexArtworkClient($this->recordingHttp(), new \Tests\Support\Logging\SpyLogger()))->fetchArt('http://plex.test', 'token', 7, 'thumb');

        self::assertGreaterThanOrEqual(2, count($this->requests));
        self::assertSame(SettingsRegistry::MEDIA_ARTWORK_ITEM_MAX_BYTES, $this->requests[0]['options']['max_bytes'] ?? null, $this->requests[0]['url']);
        foreach (array_slice($this->requests, 1) as $request) {
            self::assertSame(SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES, $request['options']['max_bytes'] ?? null, $request['url']);
        }
    }

    /**
     * A cover's id and file name stand for one folder and one file of it. A dot segment would take
     * the request, with the API key, to another address of the media manager.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function coversOutsideTheirFolder(): iterable
    {
        yield 'parent id' => ['..', 'poster.jpg'];
        yield 'parent file' => ['12', '..'];
        yield 'both' => ['..', 'system'];
        yield 'current id' => ['.', 'poster.jpg'];
        yield 'named id' => ['config', 'poster.jpg'];
        yield 'dotted file' => ['12', '.hidden'];
        yield 'empty id' => ['', 'poster.jpg'];
    }

    #[DataProvider('coversOutsideTheirFolder')]
    public function testACoverOutsideItsFolderIsNeverAskedFor(string $coverId, string $filename): void
    {
        $image = (new ServarrCoverClient($this->recordingHttp()))->fetchCover('http://sonarr.test', 'sonarr', $coverId, $filename, 'key');

        self::assertNull($image);
        self::assertSame([], array_column($this->requests, 'url'));
    }

    private function assertEveryRequestCapped(int $bytes): void
    {
        foreach ($this->requests as $request) {
            self::assertSame($bytes, $request['options']['max_bytes'] ?? null, $request['url']);
        }
    }
}
