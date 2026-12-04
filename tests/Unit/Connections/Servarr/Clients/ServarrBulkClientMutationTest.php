<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/** Exercises bulk stream recovery and projection across multiple records. */
final class ServarrBulkClientMutationTest extends TestCase
{
    public function testMalformedRowsDoNotStopTheCatalogAndScalarAliasesBecomeStrings(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink): array {
            self::assertIsResource($sink);
            fwrite($sink, '[null,{}, {"id":1,"path":"/one","alternateTitles":[false,0,12,{},"",{"title":"Alias"}]}, {"id":2,"path":"/two","alternateTitles":[{"title":"Second"}]}]');
            return Fixture::response();
        });
        $client = new ServarrBulkClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $map = iterator_to_array($client->getAllItemsByPath(new ServarrContext($meta, '/media', 'https://fixture.invalid', 'key'))->items());
        self::assertSame(['/one', '/two'], array_keys($map));
        self::assertSame(['0', '12', 'Alias'], $map['/one']['alternateTitles']);
        self::assertSame(['Second'], $map['/two']['alternateTitles']);
    }

    public function testAStreamErrorDiscardsEveryPartialRecord(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink): array {
            self::assertIsResource($sink);
            fwrite($sink, '[{"id":1,"path":"/one"},');
            return Fixture::response();
        });
        $tracker = new ServarrFetchFailureTracker();
        $client = new ServarrBulkClient(new SpyLogger(), $http, $tracker);
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        self::assertCount(0, $client->getAllItemsByPath(new ServarrContext($meta, '/media', 'https://fixture.invalid', 'key')));
        self::assertSame(1, $tracker->count());
    }
}
