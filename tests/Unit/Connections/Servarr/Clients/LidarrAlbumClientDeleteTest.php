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

/** Verifies Lidarr's album-only delete and exclusion proof contract. */
final class LidarrAlbumClientDeleteTest extends TestCase
{
    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/music', 'http://lidarr', 'key');
    }

    /**
     * A client whose between-attempt wait costs nothing.
     *
     * The exclusion proof retries, because Lidarr's DELETE returns before the row it
     * promised is readable. Left with the real wait, every test that never produces the
     * row would sit here for the full retry budget.
     *
     * @param list<int> $waits filled with each wait the client asked for
     */
    private function client(HttpClient $http, array &$waits = [], ?ServarrFetchFailureTracker $tracker = null): LidarrAlbumClient
    {
        return new LidarrAlbumClient(
            new SpyLogger(),
            $http,
            $tracker ?? new ServarrFetchFailureTracker(),
            static function (int $microseconds) use (&$waits): void {
                $waits[] = $microseconds;
            },
        );
    }

    /**
     * A refusal's words come from whatever answers at the connection's address, which can be a proxy
     * whose error page repeats the request, so the failure keeps them without the connection's key.
     */
    public function testARefusedRemovalWhoseWordsRepeatTheKeyNamesNoKey(): void
    {
        $context = new ServarrContext($this->context()->getMeta(), '/music', 'http://lidarr', 'made-up-lidarr-key-0123456789');
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn([
            'ok' => false, 'status' => 400, 'error' => null,
            'body' => 'Bad request header X-Api-Key: made-up-lidarr-key-0123456789',
        ]);

        $result = $this->client($http)->deleteAlbum($context, 55, 'album-mbid', true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Bad request header', $result->getMessage());
        self::assertStringNotContainsString('made-up-lidarr-key-0123456789', $result->getMessage());
    }

    public function testDeleteUsesAlbumEndpointAndProvesForeignAlbumExclusion(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())
            ->method('request')
            ->with(
                'DELETE',
                'http://lidarr/api/v1/album/55?deleteFiles=false&addImportListExclusion=true',
                ['X-Api-Key: key'],
            )
            ->willReturn(['ok' => true, 'status' => 200, 'body' => '', 'error' => null]);
        $http->expects(self::once())
            ->method('get')
            ->with('http://lidarr/api/v1/importlistexclusion', ['X-Api-Key: key'])
            ->willReturn([
                'ok' => true,
                'status' => 200,
                'body' => '[{"id":9,"foreignId":"album-mbid","artistName":"Album"}]',
                'error' => null,
            ]);

        $client = $this->client($http);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isSuccess());
        self::assertSame([\App\Core\Models\LogLevel::Debug, 'Lidarr album removed and its import-list exclusion was verified.'], [$result->getLogLevel(), $result->getMessage()]);
    }

    public function testMissingExclusionIsReportedAsARemovalWithoutItsExclusion(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn([
            'ok' => true,
            'status' => 200,
            'body' => '',
            'error' => null,
        ]);
        $http->method('get')->willReturn([
            'ok' => true,
            'status' => 200,
            'body' => '[]',
            'error' => null,
        ]);

        $client = $this->client($http);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue(), 'the album is gone and its exclusion is not');
        self::assertStringContainsString('no album-level import-list exclusion appeared', $result->getMessage());
    }

    /**
     * The exclusion proof survives Lidarr answering the truth a moment late.
     *
     * Measured against Lidarr 3.1.0.4875 on 2026-09-05: `DELETE /album/{id}` with
     * `addImportListExclusion=true` returns, and the exclusion collection then answers ZERO
     * matching rows for about a second before answering one. Reading once lands on the
     * empty answer, so the client reported "no album-level import-list exclusion appeared"
     * and the caller refused to delete the files. The user's delete silently did not
     * happen, under a message naming the opposite cause, for a delete that had worked.
     *
     * The proof itself stays mandatory: ASP.NET ignores an unbound query parameter without
     * complaint, so a delete that excluded nothing still has to be caught. Only the reading
     * of it retries.
     */
    public function testTheExclusionProofRetriesWhileLidarrCatchesUp(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['ok' => true, 'status' => 200, 'body' => '', 'error' => null]);

        $reads = 0;
        $http->method('get')->willReturnCallback(static function () use (&$reads): array {
            $reads++;

            return [
                'ok'     => true,
                'status' => 200,
                // Empty on the first two reads, exactly as a Lidarr server behaves.
                'body'   => $reads < 3 ? '[]' : '[{"id":1,"foreignId":"album-mbid","artistName":"A - B"}]',
                'error'  => null,
            ];
        });

        $waits = [];
        $client = $this->client($http, $waits);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue());
        self::assertSame(3, $reads, 'the proof was read until the row appeared, and then stopped');
        self::assertCount(2, $waits, 'it waited between attempts rather than spinning');
    }

    public function testDeleteWithoutExclusionDoesNotFetchExclusions(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('request')->willReturn([
            'ok' => true,
            'status' => 200,
            'body' => '',
            'error' => null,
        ]);
        $http->expects(self::never())->method('get');

        $client = $this->client($http);

        $result = $client->deleteAlbum($this->context(), 55, null, false);
        self::assertTrue($result->isSuccess());
        self::assertSame([\App\Core\Models\LogLevel::Debug, 'Lidarr album removed.'], [$result->getLogLevel(), $result->getMessage()]);
    }

    /**
     * No `foreignAlbumId`, no delete.
     *
     * The exclusion is verified by finding a row whose `foreignId` equals this value, so
     * without one there is nothing to verify against, and the verification is the only
     * thing that tells a successful exclusion from a silently ignored query parameter.
     * Deleting first and discovering that afterwards is exactly the incident: the album is
     * gone, no exclusion exists, and the next list sync brings it back.
     *
     * So the refusal has to come BEFORE the request, which is what the request expectation
     * here is for.
     */
    public function testAnAlbumWithNoForeignIdIsRefusedBeforeAnythingIsDeleted(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $http->expects(self::never())->method('get');

        $client = $this->client($http);
        $result = $client->deleteAlbum($this->context(), 55, null, true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no foreignAlbumId', $result->getMessage());
    }

    /**
     * And a `foreignAlbumId` that is nothing but whitespace is no foreign id. Lidarr stores
     * `foreignId` as text; a padded value would never equal a recorded one, so the proof
     * would fail AFTER the album had been removed.
     */
    public function testAWhitespaceForeignIdCountsAsMissing(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');

        $client = $this->client($http);

        self::assertTrue($client->deleteAlbum($this->context(), 55, "  \t ", true)->isFailure());
    }

    /**
     * The exclusion proof compares the id Lidarr recorded against the one asked for. A row
     * for a DIFFERENT album is not proof: it is what a list carrying every previous
     * exclusion looks like, and matching on "some row exists" would pass on every server
     * that has ever excluded anything.
     */
    public function testAnExclusionRowForAnotherAlbumIsNotProof(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['ok' => true, 'status' => 200, 'body' => '', 'error' => null]);
        $http->method('get')->willReturn([
            'ok' => true,
            'status' => 200,
            'body' => '[{"id":9,"foreignId":"some-other-album","artistName":"Other"}]',
            'error' => null,
        ]);

        $client = $this->client($http);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue(), 'the album is gone and its exclusion is not');
        self::assertStringContainsString('no album-level import-list exclusion appeared', $result->getMessage());
    }

    /**
     * An album Lidarr no longer has is an album already removed. The same reading
     * {@see \App\Connections\Servarr\Clients\ServarrItemClient::deleteItem()} gives a 404, and for the
     * same reason: a re-run after a partial failure must not be refused. The exclusion
     * proof still has to happen.
     */
    public function testAnAlreadyGoneAlbumStillHasItsExclusionVerified(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('request')->willReturn(['ok' => false, 'status' => 404, 'body' => '', 'error' => null]);
        $http->expects(self::exactly(2))->method('get')->willReturnCallback(static fn(string $url): array => str_ends_with($url, '/system/status')
            ? ['ok' => true, 'status' => 200, 'body' => '{"appName":"Lidarr"}', 'error' => null]
            : [
                'ok' => true,
                'status' => 200,
                'body' => '[{"id":9,"foreignId":"album-mbid","artistName":"Album"}]',
                'error' => null,
            ]);

        $tracker = new ServarrFetchFailureTracker();
        $waits = [];
        $client = $this->client($http, $waits, $tracker);

        self::assertTrue($client->deleteAlbum($this->context(), 55, 'album-mbid', true)->isSuccess());
        self::assertSame(0, $tracker->count(), 'Already-gone is not a connection problem.');
    }

    /** A 404 from an address that does not answer as Lidarr says nothing of the album, so the delete fails. */
    public function testA404FromAnAddressThatIsNotLidarrIsAFailure(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['ok' => false, 'status' => 404, 'body' => '', 'error' => null]);
        $http->method('get')->willReturn(['ok' => false, 'status' => 404, 'body' => 'Not Found', 'error' => null]);
        $tracker = new ServarrFetchFailureTracker();
        $waits = [];

        $result = $this->client($http, $waits, $tracker)->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('did not answer as Lidarr', $result->getMessage());
        self::assertSame(1, $tracker->count());
    }

    /**
     * Any other refusal is a failure and is counted as one. 403 above all, which is what a
     * key without delete rights answers, and which a 404-shaped reading would call success.
     */
    public function testARefusalThatIsNotA404IsAFailureAndIsCounted(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->method('request')->willReturn(['ok' => false, 'status' => 403, 'body' => 'forbidden', 'error' => null]);
        $http->expects(self::never())->method('get');

        $tracker = new ServarrFetchFailureTracker();
        $waits = [];
        $client = $this->client($http, $waits, $tracker);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('HTTP 403', $result->getMessage());
        self::assertSame(1, $tracker->count());
    }

    /**
     * The exclusion collection being unreadable is not the same as it being empty: the
     * album is already gone, so the caller must be told the proof is missing rather than
     * that no exclusion was created.
     */
    public function testAnUnreadableExclusionCollectionIsReportedAsUnverifiedRatherThanAbsent(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('request')->willReturn(['ok' => true, 'status' => 200, 'body' => '', 'error' => null]);
        $http->method('get')->willReturn([
            'ok' => false,
            'status' => 500,
            'body' => '',
            'error' => 'connection refused',
            'content_type' => '',
        ]);

        $client = $this->client($http);
        $result = $client->deleteAlbum($this->context(), 55, 'album-mbid', true);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue(), 'the album is gone and its exclusion is unproven');
        self::assertStringContainsString('could not be verified', $result->getMessage());
    }
}
