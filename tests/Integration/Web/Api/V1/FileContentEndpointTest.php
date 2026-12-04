<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Auth\ApiToken;
use App\Core\Files\UnreachableRootGuard;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\ConnectionController;
use App\Web\Api\V1\Controllers\EventController;
use App\Web\Api\V1\Controllers\FileController;
use App\Web\Api\V1\Controllers\FilterPresetController;
use App\Web\Api\V1\Controllers\LibraryController;
use App\Web\Api\V1\Controllers\TagController;
use App\Web\Api\V1\Controllers\TitleController;
use App\Web\Api\V1\Controllers\VolumeController;
use App\Web\Api\V1\V1LibraryRoutes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Web\CapturesResponseBytes;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `GET /api/v1/files/{id}/content` through the real route against a migrated database: a
 * file's bytes whole or by range, under `files:download`, with every answer matching its
 * schema in `api/openapi.yaml`.
 */
final class FileContentEndpointTest extends ControllerDatabaseTest
{
    use CapturesResponseBytes;

    private ?Router $router = null;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturnCallback(static function (Request $request, string $scope): ApiAuthResult {
            $token = new ApiToken(5, 'Script', $request->bearerToken(), $request->bearerToken() === 'tbr_download' ? ['files:download'] : ['library:read'], null, null, '', '', []);

            return $token->hasScope($scope) ? ApiAuthResult::success($token) : ApiAuthResult::forbidden($token, 'lacks ' . $scope);
        });
        $this->replaceService(ApiAuthGuard::class, $guard);
    }

    public function testTheWholeFileIsServedUnderItsName(): void
    {
        $response = $this->call('GET', 1);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'Content-Type' => 'video/x-matroska', 'Accept-Ranges' => 'bytes', 'Content-Length' => '7',
            'Content-Disposition' => "attachment; filename=\"episode.mkv\"; filename*=UTF-8''episode.mkv",
        ], array_intersect_key($response->getHeaders(), array_flip(['Content-Type', 'Accept-Ranges', 'Content-Length', 'Content-Disposition'])));
        self::assertSame('fixture', $this->responseBytes($response));
    }

    public function testANameOutsideAsciiKeepsAnAsciiFallback(): void
    {
        $path = $this->libraryPath . '/Example/Café Cut.srt';
        file_put_contents($path, "1\n");
        $this->seedFile(4, 1, $path);

        $response = $this->call('GET', 4);

        self::assertSame(
            "attachment; filename=\"Caf_ Cut.srt\"; filename*=UTF-8''Caf%C3%A9%20Cut.srt",
            $response->getHeaders()['Content-Disposition'] ?? null,
        );
    }

    public function testARangeIsServedAsPartialContent(): void
    {
        $middle = $this->call('GET', 1, 'bytes=1-3');
        $suffix = $this->call('GET', 1, 'bytes=-2');
        $past = $this->call('GET', 1, 'bytes=7-');

        self::assertSame([206, 'bytes 1-3/7', 'ixt'], [$middle->getStatusCode(), $middle->getHeaders()['Content-Range'] ?? null, $this->responseBytes($middle)]);
        self::assertSame('re', $this->responseBytes($suffix));
        self::assertSame([416, 'bytes */7', ''], [$past->getStatusCode(), $past->getHeaders()['Content-Range'] ?? null, $this->responseBytes($past)]);
        self::assertSame(200, $this->call('GET', 1, 'bytes=0-1,4-5')->getStatusCode());
    }

    public function testAHeadAnswersTheHeadersAlone(): void
    {
        $response = $this->call('HEAD', 1, 'bytes=0-3');

        self::assertSame([206, '4', ''], [$response->getStatusCode(), $response->getHeaders()['Content-Length'] ?? null, $this->responseBytes($response)]);
    }

    public function testAVersionWithNoBytesIsNotFound(): void
    {
        foreach ([2, 3, 99] as $id) {
            $response = $this->call('GET', $id);
            self::assertSame([404, 'not_found'], [$response->getStatusCode(), $this->responseValue($response, 'code')], 'file ' . $id);
        }
    }

    /** A file whose drive gives no answer is unavailable for now, not gone. */
    public function testAFileOnADriveThatDoesNotAnswerIsUnavailable(): void
    {
        $this->replaceService(UnreachableRootGuard::class, ProbeGuardFactory::skipping($this->libraryPath . '/Example/episode.mkv'));

        $response = $this->call('GET', 1);

        self::assertSame([503, 'unavailable'], [$response->getStatusCode(), $this->responseValue($response, 'code')]);
    }

    public function testTheBytesNeedTheDownloadScope(): void
    {
        $response = $this->call('GET', 1, null, 'tbr_reader');

        self::assertSame([403, 'forbidden'], [$response->getStatusCode(), $this->responseValue($response, 'code')]);
    }

    private function call(string $method, int $id, ?string $range = null, string $token = 'tbr_download'): Response
    {
        $headers = ['Authorization' => 'Bearer ' . $token];
        if ($range !== null) {
            $headers['Range'] = $range;
        }
        $response = $this->router()->dispatch(new Request($method, '/api/v1/files/' . $id . '/content', [], $headers));
        self::assertNotNull($response);
        OpenApiResponseValidator::assertMatches($response, '/files/{id}/content', 'GET');

        return $response;
    }

    private function router(): Router
    {
        if ($this->router === null) {
            $this->router = new Router();
            V1LibraryRoutes::register(
                $this->router,
                $this->service(LibraryController::class),
                $this->service(TitleController::class),
                $this->service(VolumeController::class),
                $this->service(FileController::class),
                $this->service(TagController::class),
                $this->service(EventController::class),
                $this->service(ConnectionController::class),
                $this->service(FilterPresetController::class),
            );
        }

        return $this->router;
    }
}
