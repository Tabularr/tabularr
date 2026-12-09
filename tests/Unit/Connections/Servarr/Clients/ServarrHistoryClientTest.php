<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The history since a moment is asked for on each type's own API version and handed over record
 * by record, and a failed read is a failure.
 */
final class ServarrHistoryClientTest extends TestCase
{
    public function testTheHistorySinceAMomentIsReadOnTheTypesApiVersion(): void
    {
        $urls = [];
        $client = $this->client(200, '[{"id": 7, "eventType": "downloadFolderImported"}, "junk"]', $urls);
        $heard = [];
        $hear = static function (array $record) use (&$heard): void {
            $heard[] = $record;
        };

        $sonarr = $client->eachSince($this->context('sonarr'), 1795245000, $hear);
        $lidarr = $client->eachSince($this->context('lidarr'), 1795245000, $hear);

        self::assertTrue($sonarr->isSuccess(), $sonarr->getMessage());
        self::assertSame(1, $sonarr->getValue(), 'An entry that is no record is not counted.');
        self::assertTrue($lidarr->isSuccess(), $lidarr->getMessage());
        self::assertSame([['id' => 7, 'eventType' => 'downloadFolderImported'], ['id' => 7, 'eventType' => 'downloadFolderImported']], $heard);
        self::assertSame([
            'http://host.test/api/v3/history/since?date=2026-11-21T07%3A10%3A00Z',
            'http://host.test/api/v1/history/since?date=2026-11-21T07%3A10%3A00Z',
        ], $urls);
    }

    /**
     * A page of the history is asked for newest first on each type's own API version, and the
     * records of its list are handed over one at a time, whatever fields come before the list.
     */
    public function testAPageOfTheHistoryHandsOverTheRecordsOfItsList(): void
    {
        $urls = [];
        $client = $this->client(200, '{"page": 2, "pageSize": 3, "sortKey": "date", "sortDirection": "descending", "totalRecords": 5, "records": [{"id": 9, "sourceTitle": "a \"records\": [ title"}, {"id": 8}, "junk"]}', $urls);
        $heard = [];
        $hear = static function (array $record) use (&$heard): void {
            $heard[] = $record['id'];
        };

        $sonarr = $client->eachOnPage($this->context('sonarr'), 2, 3, $hear);
        $lidarr = $client->eachOnPage($this->context('lidarr'), 1, 5000, $hear, 1024);

        self::assertTrue($sonarr->isSuccess(), $sonarr->getMessage());
        self::assertSame(2, $sonarr->getValue(), 'An entry that is no record is not counted.');
        self::assertTrue($lidarr->isSuccess(), $lidarr->getMessage());
        self::assertSame([9, 8, 9, 8], $heard);
        self::assertSame([
            'http://host.test/api/v3/history?page=2&pageSize=3&sortKey=date&sortDirection=descending',
            'http://host.test/api/v1/history?page=1&pageSize=5000&sortKey=date&sortDirection=descending',
        ], $urls);
    }

    /** An answer without a list of records is a failure, counted once, which hands over nothing. */
    public function testAPageWithoutAListOfRecordsIsAFailure(): void
    {
        $urls = [];
        $failures = new ServarrFetchFailureTracker();
        $heard = 0;

        $result = $this->client(200, '[{"id": 7}]', $urls, $failures)->eachOnPage($this->context('radarr'), 1, 5000, static function () use (&$heard): void {
            $heard++;
        });

        self::assertTrue($result->isFailure());
        self::assertSame(0, $heard);
        self::assertSame(1, $failures->count());
    }

    public function testAFailedReadIsAFailure(): void
    {
        $urls = [];
        $failures = new ServarrFetchFailureTracker();
        $result = $this->client(503, '', $urls, $failures)->eachSince($this->context('radarr'), 1795245000, static function (): void {});

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not read the history of History connection', $result->getMessage());
        self::assertSame(1, $failures->count());
    }

    /** An answer cut short hands over the records before the cut and is a failure, counted once. */
    public function testAnAnswerCutShortIsAFailureAfterTheRecordsBeforeTheCut(): void
    {
        $urls = [];
        $failures = new ServarrFetchFailureTracker();
        $heard = 0;

        $result = $this->client(200, '[{"id": 7}, {"id": 8}, {"id":', $urls, $failures)->eachSince($this->context('sonarr'), 1795245000, static function () use (&$heard): void {
            $heard++;
        });

        self::assertTrue($result->isFailure());
        self::assertSame(2, $heard);
        self::assertSame(1, $failures->count());
    }

    /**
     * The read asks for the size and time limits its caller names, and for neither when it names
     * none. A read with a size limit logs its own failure, because an answer past the limit is the
     * caller's choice and not an error, so it asks the HTTP client to log nothing.
     */
    public function testTheReadTakesItsCallersLimits(): void
    {
        $urls = [];
        $options = [];
        $client = $this->client(200, '[]', $urls, null, $options);

        $plain = $client->eachSince($this->context('sonarr'), 1795245000, static function (): void {});
        $limited = $client->eachSince($this->context('sonarr'), 1795245000, static function (): void {}, 1024, 600);

        self::assertTrue($plain->isSuccess(), $plain->getMessage());
        self::assertTrue($limited->isSuccess(), $limited->getMessage());

        self::assertSame([['log_failure' => false], ['log_failure' => false, 'max_bytes' => 1024, 'timeout' => 600]], $options);
    }

    /**
     * @param list<string> $urls
     * @param list<array<string, mixed>> $options
     */
    private function client(int $status, string $body, array &$urls, ?ServarrFetchFailureTracker $failures = null, array &$options = []): ServarrHistoryClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getToStream')->willReturnCallback(static function (string $url, $sink, array $headers = [], array $asked = []) use (&$urls, &$options, $status, $body): array {
            if (!is_resource($sink)) {
                self::fail('The streaming client supplies a writable resource.');
            }
            $urls[] = $url;
            $options[] = $asked;
            if ($status === 200) {
                fwrite($sink, $body);
            }

            return ['ok' => $status === 200, 'status' => $status, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
        });

        return new ServarrHistoryClient(new SpyLogger(), $http, $failures ?? new ServarrFetchFailureTracker());
    }

    private function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        if ($meta === null) {
            self::fail('The fixture requires a supported Servarr type.');
        }
        return new ServarrContext($meta, '', 'http://host.test', 'history-key', connectionName: 'History connection');
    }
}
