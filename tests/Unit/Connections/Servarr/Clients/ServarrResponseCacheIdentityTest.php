<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * What each per-item Servarr cache is keyed BY, as opposed to how big it is
 * ({@see ServarrResponseCacheBoundsTest}).
 *
 * Every one of these clients is a container singleton and every one of them is handed a
 * {@see ServarrContext} per call. So one instance serves every configured connection in
 * turn. Two Sonarr instances (a 4K one beside the main one is the ordinary setup) number
 * their series independently, so `series 7` names a different show on each. A cache keyed
 * by the id alone answers the second connection with the first one's record: no error, no
 * warning, and a title decorated with another server's files.
 *
 * The base URL is the discriminator, because it is the one part of a connection that
 * cannot be shared. The product type sits in two of these keys as well and is not asserted
 * here. A base URL belongs to exactly one *arr, so dropping the type cannot collide.
 */
final class ServarrResponseCacheIdentityTest extends TestCase
{
    private const string FIRST = 'http://sonarr-main.test';
    private const string SECOND = 'http://sonarr-4k.test';

    public function testFilesCachedForOneConnectionAreNotServedToAnother(): void
    {
        $http = $this->routedHttpClient([
            self::FIRST  => [$this->fileRecord(7, 11, '/media/Main/S01E01.mkv')],
            self::SECOND => [$this->fileRecord(7, 22, '/media/4K/S01E01.mkv')],
        ]);
        $client = new ServarrFilesClient(self::createStub(LoggerInterface::class), $http['client'], new ServarrFetchFailureTracker());

        $first = $client->getFiles($this->context(self::FIRST), 7);
        $second = $client->getFiles($this->context(self::SECOND), 7);

        self::assertSame(2, $http['calls']->count, 'The second connection must be asked; its series 7 is a different show.');
        self::assertSame('/media/Main/S01E01.mkv', $first[0]->path);
        self::assertSame('/media/4K/S01E01.mkv', $second[0]->path);
    }

    public function testAnItemCachedForOneConnectionIsNotServedToAnother(): void
    {
        $http = $this->routedHttpClient([
            self::FIRST  => ['id' => 7, 'title' => 'Main library show'],
            self::SECOND => ['id' => 7, 'title' => '4K library show'],
        ]);
        $client = new ServarrItemClient(self::createStub(LoggerInterface::class), $http['client'], new ServarrFetchFailureTracker());

        $first = $client->getItem($this->context(self::FIRST), 7);
        $second = $client->getItem($this->context(self::SECOND), 7);

        self::assertSame(2, $http['calls']->count);
        self::assertSame('Main library show', $first['title'] ?? null);
        self::assertSame('4K library show', $second['title'] ?? null);
    }

    /**
     * The lookup cache is the one where a collision is most plausible: the key is an
     * EXTERNAL id, so both servers are genuinely asked about the same tvdb series, and both
     * answer with their own internal id for it. Serving the first answer to the second
     * connection points every later call at a series that server does not have.
     */
    public function testALookupIsCachedPerConnectionRatherThanPerExternalId(): void
    {
        $http = $this->routedHttpClient([
            self::FIRST  => [['id' => 101, 'title' => 'Example']],
            self::SECOND => [['id' => 202, 'title' => 'Example']],
        ]);
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrLookupClient($logger, $http['client'], $failures, new ServarrItemClient($logger, $http['client'], $failures));

        $first = $client->lookupItemId($this->context(self::FIRST), '12345');
        $second = $client->lookupItemId($this->context(self::SECOND), '12345');

        self::assertSame(2, $http['calls']->count);
        self::assertSame(101, $first);
        self::assertSame(202, $second);
    }

    /**
     * API shape drift is reported once per (connection, field set) so a walk of a large library
     * cannot flood the log with one line. "Once" must not mean once for the whole process:
     * the second connection is a different server, possibly on a different version, and its
     * drift is news.
     */
    public function testFieldDriftIsReportedOncePerConnectionRatherThanOncePerProcess(): void
    {
        $drifted = $this->fileRecord(7, 11, '/media/a.mkv') + ['unexpectedField' => 'boom'];
        $http = $this->routedHttpClient([
            self::FIRST  => [$drifted, $drifted],
            self::SECOND => [$drifted],
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))
            ->method('warning')
            ->with(self::stringContains('unexpectedField'));

        $client = new ServarrFilesClient($logger, $http['client'], new ServarrFetchFailureTracker());
        $client->getFiles($this->context(self::FIRST), 7);
        $client->getFiles($this->context(self::SECOND), 7);
    }

    /**
     * @return array<string, mixed>
     */
    private function fileRecord(int $seriesId, int $id, string $path): array
    {
        return [
            'seriesId'            => $seriesId,
            'seasonNumber'        => 1,
            'relativePath'        => basename($path),
            'path'                => $path,
            'size'                => 1,
            'dateAdded'           => '2025-03-25T01:47:44Z',
            'releaseGroup'        => '',
            'languages'           => [],
            'quality'             => [],
            'customFormats'       => [],
            'customFormatScore'   => 0,
            'indexerFlags'        => 0,
            'releaseType'         => 'singleEpisode',
            'mediaInfo'           => [],
            'qualityCutoffNotMet' => false,
            'id'                  => $id,
        ];
    }

    /**
     * Answers per base URL, so a cache that mixes two connections up is visible in the
     * payload rather than only in a call count.
     *
     * @param array<string, mixed> $payloadByBaseUrl
     * @return array{client: HttpClient, calls: object{count: int}}
     */
    private function routedHttpClient(array $payloadByBaseUrl): array
    {
        $calls = new class {
            public int $count = 0;
        };

        $client = self::createStub(HttpClient::class);
        $client->method('get')->willReturnCallback(
            static function (string $url) use ($payloadByBaseUrl, $calls): array {
                $calls->count++;
                $payload = null;
                foreach ($payloadByBaseUrl as $baseUrl => $candidate) {
                    if (str_starts_with($url, $baseUrl)) {
                        $payload = $candidate;
                        break;
                    }
                }
                self::assertNotNull($payload, 'No payload routed for ' . $url);

                return [
                    'ok'           => true,
                    'status'       => 200,
                    'body'         => json_encode($payload, JSON_THROW_ON_ERROR),
                    'error'        => null,
                    'content_type' => 'application/json',
                ];
            },
        );

        return ['client' => $client, 'calls' => $calls];
    }

    private function context(string $baseUrl): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/title', $baseUrl, 'api-key');
    }
}
