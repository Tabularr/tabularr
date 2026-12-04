<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The per-item Servarr response caches must be bounded.
 *
 * They were plain arrays keyed by item id, and every caller that walks the library. The
 * Servarr sync visits each title exactly once. Turned them into a growing copy of the remote
 * API: on the production server a full refresh accumulated ~384k episode records and ~384k file
 * records and exhausted the worker's 1 GB limit mid-walk. Each cache now keeps
 * {@see SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES} entries, which is what the
 * repeat asks of one title's processing actually need.
 */
final class ServarrResponseCacheBoundsTest extends TestCase
{
    private const int CAPACITY = SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES;

    public function testEpisodeCacheServesRepeatsButDoesNotGrowWithTheWalk(): void
    {
        $http = $this->countingHttpClient([['id' => 1, 'seasonNumber' => 1, 'episodeNumber' => 1]]);
        $client = new SonarrEpisodeClient(self::createStub(LoggerInterface::class), $http['client'], new ServarrFetchFailureTracker());
        $context = $this->createContext('sonarr');

        $client->getEpisodes($context, 1);
        $client->getEpisodes($context, 1);
        self::assertSame(1, $http['calls']->count, 'A repeat ask for the same series is a cache hit.');

        // Walk past capacity, then come back to the first series.
        for ($seriesId = 2; $seriesId <= self::CAPACITY + 1; $seriesId++) {
            $client->getEpisodes($context, $seriesId);
        }
        $callsAfterWalk = $http['calls']->count;
        $client->getEpisodes($context, 1);

        self::assertSame($callsAfterWalk + 1, $http['calls']->count, 'The coldest series was evicted rather than held for the whole run.');
    }

    public function testFilesCacheServesRepeatsButDoesNotGrowWithTheWalk(): void
    {
        $http = $this->countingHttpClient([[
            'seriesId' => 1, 'relativePath' => 'a.mkv', 'path' => '/media/a.mkv', 'id' => 1,
        ]]);
        $client = new ServarrFilesClient(
            self::createStub(LoggerInterface::class),
            $http['client'],
            new ServarrFetchFailureTracker(),
        );
        $context = $this->createContext('sonarr');

        $client->getFiles($context, 1);
        $client->getFiles($context, 1);
        self::assertSame(1, $http['calls']->count);

        for ($itemId = 2; $itemId <= self::CAPACITY + 1; $itemId++) {
            $client->getFiles($context, $itemId);
        }
        $callsAfterWalk = $http['calls']->count;
        $client->getFiles($context, 1);

        self::assertSame($callsAfterWalk + 1, $http['calls']->count);
    }

    public function testLookupCacheServesRepeatsButDoesNotGrowWithTheWalk(): void
    {
        $http = $this->countingHttpClient([['id' => 99, 'title' => 'Example']]);
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http['client'], $failures, new ServarrItemClient($logger, $http['client'], $failures));
        $context = $this->createContext('sonarr');

        $client->lookupItemId($context, 'tvdb-1');
        $client->getLookupItem($context, 'tvdb-1');
        self::assertSame(1, $http['calls']->count, 'Both readers share the one cached lookup.');

        for ($i = 2; $i <= self::CAPACITY + 1; $i++) {
            $client->lookupItemId($context, 'tvdb-' . $i);
        }
        $callsAfterWalk = $http['calls']->count;
        $client->lookupItemId($context, 'tvdb-1');

        self::assertSame($callsAfterWalk + 1, $http['calls']->count);
    }

    public function testItemCacheServesRepeatsButDoesNotGrowWithTheWalk(): void
    {
        $http = $this->countingHttpClient(['id' => 1, 'title' => 'Example']);
        $client = new ServarrItemClient(self::createStub(LoggerInterface::class), $http['client'], new ServarrFetchFailureTracker());
        $context = $this->createContext('sonarr');

        $client->getItem($context, 1);
        $client->getItem($context, 1);
        self::assertSame(1, $http['calls']->count);

        for ($itemId = 2; $itemId <= self::CAPACITY + 1; $itemId++) {
            $client->getItem($context, $itemId);
        }
        $callsAfterWalk = $http['calls']->count;
        $client->getItem($context, 1);

        self::assertSame($callsAfterWalk + 1, $http['calls']->count);
    }

    /**
     * @param array<mixed> $payload
     * @return array{client: HttpClient, calls: object{count: int}}
     */
    private function countingHttpClient(array $payload): array
    {
        $calls = new class {
            public int $count = 0;
        };

        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(static function () use ($payload, $calls): array {
            $calls->count++;
            return [
                'ok'           => true,
                'status'       => 200,
                'body'         => json_encode($payload, JSON_THROW_ON_ERROR),
                'error'        => null,
                'content_type' => 'application/json',
            ];
        });

        return ['client' => $client, 'calls' => $calls];
    }

    private function createContext(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/title', 'http://' . $type . '.test', 'api-key', 1, ucfirst($type));
    }
}
