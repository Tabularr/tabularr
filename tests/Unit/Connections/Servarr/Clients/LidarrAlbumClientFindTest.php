<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see LidarrAlbumClient::findAlbum()}, the read an album removal makes of the id it is
 * about to delete. The removal goes ahead only on a record of that id, stops with nothing to do
 * when Lidarr itself says the album is gone, and fails on every other answer.
 */
final class LidarrAlbumClientFindTest extends TestCase
{
    /** The album is read from its own address and believed when it carries the id asked for. */
    public function testTheAlbumIsReadByItsId(): void
    {
        $found = $this->client(200, '{"id":4,"foreignAlbumId":"mbid-4","title":"Album"}', $asked)->findAlbum($this->context(), 4);

        self::assertTrue($found->isSuccess());
        self::assertFalse($found->isNoOp());
        self::assertSame('mbid-4', $found->getValue()['foreignAlbumId']);
        self::assertSame(['http://lidarr/api/v1/album/4'], $asked);
    }

    /** A 404 from Lidarr itself is an album that is gone, which leaves nothing to remove. */
    public function testA404FromLidarrIsAnAlbumThatIsGone(): void
    {
        $tracker = new ServarrFetchFailureTracker();
        $found = $this->client(404, '{"message":"NotFound"}', $asked, $tracker)->findAlbum($this->context(), 4);

        self::assertTrue($found->isNoOp());
        self::assertSame(0, $tracker->count());
    }

    /**
     * Every other answer is a failure, so nothing is removed on it: a 404 from an address that is
     * not Lidarr, a page with status 200, a record of another id, a list, and a server error.
     */
    public function testAnAnswerThatIsNotTheAlbumIsAFailure(): void
    {
        $answers = [
            'a 404 from a stranger' => [404, 'Not Found', '<html>Not Found</html>'],
            'a sign-in page' => [200, '<html>Sign in</html>', null],
            'another id' => [200, '{"id":5,"foreignAlbumId":"mbid-5"}', null],
            'a list' => [200, '[{"id":4}]', null],
            'a record cut off' => [200, '{"id":4,"foreignAl', null],
            'a server error' => [500, '', null],
        ];
        foreach ($answers as $why => [$status, $body, $statusAnswer]) {
            $tracker = new ServarrFetchFailureTracker();
            $found = $this->client($status, $body, $asked, $tracker, $statusAnswer ?? '{"appName":"Lidarr","version":"3.1.0"}')->findAlbum($this->context(), 4);

            self::assertTrue($found->isFailure(), $why);
            self::assertSame(1, $tracker->count(), $why);
        }
    }

    /**
     * @param list<string>|null $asked
     * @param-out list<string> $asked
     */
    private function client(int $status, string $body, ?array &$asked = null, ?ServarrFetchFailureTracker $tracker = null, string $statusAnswer = '{"appName":"Lidarr","version":"3.1.0"}'): LidarrAlbumClient
    {
        $asked = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url) use ($status, $body, $statusAnswer, &$asked): array {
            if (str_ends_with($url, '/system/status')) {
                return ['ok' => true, 'status' => 200, 'body' => $statusAnswer, 'error' => null];
            }
            $asked[] = $url;

            return ['ok' => $status < 300, 'status' => $status, 'body' => $body, 'error' => null];
        });

        return new LidarrAlbumClient(new SpyLogger(), $http, $tracker ?? new ServarrFetchFailureTracker(), static function (int $microseconds): void {});
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/music', 'http://lidarr', 'key');
    }
}
