<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use PHPUnit\Framework\Assert;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;

/**
 * The TMDB answers a client test replays, and an HTTP client that replays a queue of them.
 *
 * A name the contract recordings hold, such as `authentication` and `authentication-401`, is
 * read from `tests/Fixtures/Contracts/themoviedb/`. The rest are under `fixtures/`: the 401s
 * with no key and with a refused read token, which share the 200's URL and so cannot be
 * contract recordings, and the 429 from TMDB's errors page, because a 429 is not provoked on
 * purpose. No fixture holds a key.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class TmdbFixtures
{
    /**
     * @param array<string, string> $headers response headers beside the recorded content type
     * @return HttpResponse
     */
    public static function response(string $name, array $headers = []): array
    {
        if (!is_file(__DIR__ . '/fixtures/' . $name . '.json')) {
            $recorded = ContractFixtureLibrary::load('themoviedb', $name);
            Assert::assertInstanceOf(ContractFixture::class, $recorded, is_string($recorded) ? $recorded : '');
            $contentType = Cast::toString($recorded->responseHeaders['content-type'] ?? 'application/json');

            return [
                'ok'           => $recorded->status < 400,
                'status'       => $recorded->status,
                'body'         => $recorded->bodyJson(),
                'error'        => null,
                'errno'        => 0,
                'content_type' => $contentType,
                'headers'      => $headers + ['content-type' => $contentType],
            ];
        }
        $fixture = Cast::toStringKeyedArray(Json::decodeValue((string) file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), $error));
        $response = Cast::toStringKeyedArray($fixture['response'] ?? null);
        $status = Cast::toInt($response['status'] ?? null);
        $contentType = Cast::toString(Cast::toStringKeyedArray($response['headers'] ?? null)['content-type'] ?? null);

        return [
            'ok'           => $status < 400,
            'status'       => $status,
            'body'         => (string) Json::encodeValue($response['body'] ?? null),
            'error'        => null,
            'errno'        => 0,
            'content_type' => $contentType,
            'headers'      => $headers + ['content-type' => $contentType],
        ];
    }

    /**
     * The body of a contract recording, decoded, for a test that maps an answer without a client.
     *
     * @return array<string, mixed>
     */
    public static function answer(string $name): array
    {
        $recorded = ContractFixtureLibrary::load('themoviedb', $name);
        Assert::assertInstanceOf(ContractFixture::class, $recorded, is_string($recorded) ? $recorded : '');

        return Cast::toStringKeyedArray($recorded->bodyArray());
    }

    /**
     * The answer cURL gives when nothing answers within the timeout: status 0 and errno 28.
     *
     * @return HttpResponse
     */
    public static function timeout(): array
    {
        return [
            'ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out after 30001 milliseconds with 0 bytes received',
            'errno' => 28, 'content_type' => '',
        ];
    }

    /**
     * A client that answers each GET with the next response in the queue and records what it sent.
     *
     * @param list<HttpResponse> $responses
     */
    public static function client(array $responses): ScriptedHttpClient
    {
        return new ScriptedHttpClient($responses);
    }
}
