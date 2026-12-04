<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\RecordedExchange;

/**
 * One captured exchange: how its request is read back, and what happens to a body the
 * recorder deliberately cut short.
 */
final class RecordedExchangeTest extends TestCase
{
    public function testTheQueryStringIsParsedOutOfTheRecordedUrl(): void
    {
        $exchange = self::exchange('http://sonarr.fixture/api/v3/episodefile?seriesId=1&sortKey=path', '[]');

        self::assertSame(['seriesId' => '1', 'sortKey' => 'path'], $exchange->query());
    }

    public function testAUrlWithoutAQueryStringYieldsAnEmptyMap(): void
    {
        self::assertSame([], self::exchange('http://sonarr.fixture/api/v3/tag', '[]')->query());
    }

    /**
     * Percent-encoding is decoded, because the Fields list a contract test compares against
     * is `Path,MediaSources,…` and not `Path%2CMediaSources`.
     */
    public function testAPercentEncodedParameterIsDecoded(): void
    {
        $exchange = self::exchange('http://jellyfin.fixture/Items?Fields=Path%2CMediaSources', '{}');

        self::assertSame(['Fields' => 'Path,MediaSources'], $exchange->query());
    }

    /**
     *  A repeated parameter comes back as a LIST, in the order it was sent.
     *
     * It is the only form Lidarr's batch album route accepts. The comma-joined one
     * answers 400. So collapsing it, as `parse_str()` does, would record the request as
     * something the product rejects.
     */
    public function testARepeatedParameterIsKeptAsAListInTheOrderItWasSent(): void
    {
        $exchange = self::exchange('http://lidarr.fixture/api/v1/album?albumIds=76929&albumIds=14', '[]');

        self::assertSame(['albumIds' => ['76929', '14']], $exchange->query());
    }

    public function testAParameterSentOnceStaysAPlainString(): void
    {
        $exchange = self::exchange('http://lidarr.fixture/api/v1/track?albumId=7', '[]');

        self::assertSame(['albumId' => '7'], $exchange->query());
    }

    public function testAParameterWithNoValueIsRecordedAsAnEmptyString(): void
    {
        self::assertSame(['flag' => ''], self::exchange('http://x.fixture/a?flag', '[]')->query());
    }

    public function testAWellFormedBodyDecodesWhole(): void
    {
        $exchange = self::exchange('http://sonarr.fixture/api/v3/tag', '[{"id":1,"label":"kids"}]');

        $decoded = $exchange->decode();
        self::assertSame([['id' => 1, 'label' => 'kids']], $decoded->value);
        self::assertFalse($decoded->truncated, 'A body that parsed whole was never salvaged.');
    }

    public function testAnEmptyBodyDecodesToNullRatherThanAnEmptyList(): void
    {
        self::assertNull(self::exchange('http://plex.fixture/library/sections/1/refresh', '')->decode()->value);
    }

    /**
     *  The byte-capped case. `GET /api/v3/movie` is 165.9 MB and the recorder abandons the
     * transfer partway, so what arrived is a valid array prefix followed by half a record.
     * The complete leading elements are salvaged; the half is dropped.
     */
    public function testATruncatedListIsSalvagedToItsCompleteLeadingElements(): void
    {
        $truncated = '[{"id":1,"title":"A"},{"id":2,"title":"B"},{"id":3,"tit';

        $decoded = self::exchange('http://radarr.fixture/api/v3/movie', $truncated)->decode();

        self::assertSame([['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B']], $decoded->value);
        self::assertTrue($decoded->truncated, 'The salvage has to be declared: the list length is now unknown.');
    }

    /**
     *  And only a list is salvaged. An HTML error page or a truncated object recorded as
     * `[]` would be a fixture that lies quietly. So anything that is not a JSON array
     * stays null and the recorder reports the case as unusable.
     */
    public function testAnUnparseableNonListBodyStaysNullRatherThanBecomingAnEmptyList(): void
    {
        foreach (['<html>502 Bad Gateway</html>', '{"error":"trunc'] as $body) {
            $decoded = self::exchange('http://radarr.fixture/api/v3/movie', $body)->decode();
            self::assertNull($decoded->value);
            self::assertFalse($decoded->truncated, 'Nothing was salvaged, so nothing may claim to have been.');
        }
    }

    private static function exchange(string $url, string $body): RecordedExchange
    {
        return new RecordedExchange('GET', $url, 200, [], $body);
    }
}
