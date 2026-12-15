<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\SonarrSeriesTypeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** The types of every series of a Sonarr come from one request, and an answer that cannot be read gives none. */
final class SonarrSeriesTypeClientTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    /** @return Result<array<int, SonarrSeriesType>> */
    private function fetch(int $status, string $body): Result
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(function (string $url, $sink) use ($status, $body): array {
            $this->asked[] = $url;
            self::assertIsResource($sink);
            fwrite($sink, $body);

            return ['ok' => $status === 200, 'status' => $status, 'body' => '', 'error' => $status === 200 ? null : 'HTTP ' . $status, 'errno' => 0, 'content_type' => 'application/json'];
        });
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new SonarrSeriesTypeClient(new SpyLogger(), $http, new ServarrFetchFailureTracker())
            ->fetchAll(new ServarrContext($meta, '/tv', 'http://sonarr.test', 'key', 1, 'Sonarr'));
    }

    public function testEachSeriesTypeIsReadInOneRequest(): void
    {
        $read = $this->fetch(200, (string) json_encode([
            ['id' => 1, 'title' => 'A', 'seriesType' => 'standard', 'seasons' => [['seasonNumber' => 1]]],
            ['id' => 2, 'title' => 'B', 'seriesType' => 'daily'],
            ['id' => 3, 'title' => 'C', 'seriesType' => 'anime'],
            ['id' => 4, 'title' => 'D', 'seriesType' => 'weekly'],
            ['title' => 'no ID', 'seriesType' => 'anime'],
        ]));

        self::assertTrue($read->isSuccess());
        self::assertSame([1 => SonarrSeriesType::Standard, 2 => SonarrSeriesType::Daily, 3 => SonarrSeriesType::Anime], $read->getValue());
        self::assertSame(['http://sonarr.test/api/v3/series'], $this->asked);
    }

    public function testAnAnswerThatIsNoListOfSeriesIsAFailure(): void
    {
        foreach ([[401, '{"error":"Unauthorized"}'], [200, '{"message":"not a list"}'], [200, '[{"id":1,"seriesType":"anime"},']] as [$status, $body]) {
            $read = $this->fetch($status, $body);
            self::assertTrue($read->isFailure(), $body);
            self::assertInstanceOf(ConnectionFailure::class, ConnectionFailure::of($read), $body);
        }
    }
}
