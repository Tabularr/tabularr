<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;

/**
 * The committed envelope: what it refuses to load, and what it guarantees on the way back
 * out.
 */
final class ContractFixtureTest extends TestCase
{
    /**
     *  A fixture with no stamps is not a slightly worse fixture. It is one nobody can
     * tell a product upgrade from, which is the only reason the stamps exist. So the
     * envelope refuses rather than defaulting, and says which field is missing.
     *
     * @return list<array{string}>
     */
    public static function requiredFields(): array
    {
        return [['product'], ['case'], ['product_version'], ['recorded_at'], ['why'], ['request'], ['response']];
    }

    #[DataProvider('requiredFields')]
    public function testLoadingRefusesAnEnvelopeMissingARequiredField(string $missing): void
    {
        $data = self::envelope();
        unset($data[$missing]);

        $result = ContractFixture::fromArray($data);

        self::assertIsString($result);
        self::assertStringContainsString($missing, $result);
    }

    /**
     * A recorded body may legitimately be `null` (an empty 200), so presence of the key.
     * not truthiness of the value is what is required.
     */
    public function testANullBodyIsAValidRecordingButAnAbsentOneIsNot(): void
    {
        $withNullBody = self::envelope();
        $withNullBody['response']['body'] = null;
        self::assertInstanceOf(ContractFixture::class, ContractFixture::fromArray($withNullBody));

        $withoutBody = self::envelope();
        unset($withoutBody['response']['body']);
        self::assertIsString(ContractFixture::fromArray($withoutBody));
    }

    public function testAScalarRequestOrResponseIsRefused(): void
    {
        $data = self::envelope();
        $data['request'] = 'GET /whatever';

        self::assertIsString(ContractFixture::fromArray($data));
    }

    public function testTheReplayKeyIsTheMethodAndTheRecordedUrl(): void
    {
        $fixture = ContractFixture::fromArray(self::envelope());
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertSame('GET http://sonarr.fixture/api/v3/series/1', $fixture->requestKey());
    }

    /**
     * The body is re-encoded exactly as a transport would hand it over, so a replayed
     * client runs its own `json_decode` on a real string rather than being handed an array
     * the production path would never see.
     */
    public function testTheBodyIsHandedBackAsJsonTheClientCanDecode(): void
    {
        $fixture = ContractFixture::fromArray(self::envelope());
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertSame('{"id":1,"path":"/fixtures/media/Series/Show"}', $fixture->bodyJson());
    }

    public function testAScalarBodyReadsBackAsAnEmptyArrayRatherThanBlowingUp(): void
    {
        $data = self::envelope();
        $data['response']['body'] = 'not an object';
        $fixture = ContractFixture::fromArray($data);
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertSame([], $fixture->bodyArray());
        self::assertSame('"not an object"', $fixture->bodyJson());
    }

    /**
     * Round-tripping must be lossless and key order stable: re-recording an unchanged
     * endpoint is meant to diff as two stamp lines, not as a reshuffle.
     */
    public function testTheEnvelopeRoundTripsWithStableKeyOrder(): void
    {
        $fixture = ContractFixture::fromArray(self::envelope());
        self::assertInstanceOf(ContractFixture::class, $fixture);

        $again = ContractFixture::fromArray($fixture->toArray());
        self::assertInstanceOf(ContractFixture::class, $again);

        // assertEquals, not assertSame: the empty maps are stdClass instances, and two
        // separately built envelopes hold different objects with identical contents.
        self::assertEquals($fixture->toArray(), $again->toArray());
        self::assertSame(
            ['product', 'case', 'product_version', 'recorded_at', 'why', 'trimmed', 'request', 'response'],
            array_keys($fixture->toArray()),
        );
    }

    public function testTheRequestQueryAndResponseHeadersAreNormalizedToStringMaps(): void
    {
        $data = self::envelope();
        $data['request']['query'] = ['seriesId' => 1];
        $data['response']['headers'] = ['date' => 'Wed, 02 Sep 2026 00:07:25 GMT'];
        $fixture = ContractFixture::fromArray($data);
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertSame(['seriesId' => '1'], $fixture->requestedQuery);
        self::assertSame(['date' => 'Wed, 02 Sep 2026 00:07:25 GMT'], $fixture->responseHeaders);
    }

    /**
     * A repeated query parameter survives the round trip as a list, because for Lidarr's
     * batch album route the repetition IS the accepted form.
     */
    public function testARepeatedQueryParameterRoundTripsAsAList(): void
    {
        $data = self::envelope();
        $data['request']['query'] = ['albumIds' => ['76929', '14'], 'x' => 'y'];
        $fixture = ContractFixture::fromArray($data);
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertSame(['76929', '14'], $fixture->queryList('albumIds'));
        self::assertSame('76929', $fixture->queryValue('albumIds'), 'The single-value read takes the first.');
        self::assertSame(['y'], $fixture->queryList('x'), 'A parameter sent once reads back as a one-entry list.');
        self::assertSame('', $fixture->queryValue('absent'));
        self::assertSame([], $fixture->queryList('absent'));
        self::assertTrue($fixture->hasQuery('x'));
        self::assertFalse($fixture->hasQuery('absent'));
    }

    /**
     *  A body salvaged out of a transfer the recorder abandoned says so, and an absent
     * flag is unambiguously false rather than a refusal. It is a property of the
     * recording, not one of the stamps that make a diff legible.
     */
    public function testTheTruncationFlagRoundTripsAndDefaultsToFalse(): void
    {
        $data = self::envelope();
        $data['response']['truncated'] = true;
        $fixture = ContractFixture::fromArray($data);
        self::assertInstanceOf(ContractFixture::class, $fixture);
        self::assertTrue($fixture->truncated);

        // The base envelope carries no `truncated` at all, which is the absent case.
        $plain = ContractFixture::fromArray(self::envelope());
        self::assertInstanceOf(ContractFixture::class, $plain);
        self::assertFalse($plain->truncated);
    }

    /**
     *  The three maps encode as JSON OBJECTS even when empty.
     *
     * PHP renders an empty array as `[]`, so `trimmed` would change JSON type with its
     * contents. The same shape sloppiness this suite exists to catch in other people's
     * APIs, committed into its own files.
     */
    public function testEmptyMapsEncodeAsObjectsRatherThanArrays(): void
    {
        $fixture = ContractFixture::fromArray(self::envelope());
        self::assertInstanceOf(ContractFixture::class, $fixture);

        $encoded = (string) json_encode($fixture->toArray());

        self::assertStringContainsString('"trimmed":{}', $encoded);
        self::assertStringContainsString('"query":{}', $encoded);
        self::assertStringContainsString('"headers":{}', $encoded);
        self::assertStringNotContainsString('[]', $encoded);
    }

    public function testAPopulatedMapStillEncodesAsAnObject(): void
    {
        $data = self::envelope();
        $data['trimmed'] = ['/Items' => 500];
        $fixture = ContractFixture::fromArray($data);
        self::assertInstanceOf(ContractFixture::class, $fixture);

        self::assertStringContainsString(
            '"trimmed":{"/Items":500}',
            (string) json_encode($fixture->toArray(), JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * @return array{
     *     product: string, case: string, product_version: string, recorded_at: string,
     *     why: string, trimmed: array<string, int>,
     *     request: array{method: string, url: string, query: array<string, string>},
     *     response: array{status: int, headers: array<string, string>, body: mixed}
     * }
     */
    private static function envelope(): array
    {
        return [
            'product' => 'sonarr',
            'case' => 'item-detail',
            'product_version' => '4.0.19.3007',
            'recorded_at' => '2026-09-02T00:07:11+00:00',
            'why' => 'The targeted item record.',
            'trimmed' => [],
            'request' => [
                'method' => 'GET',
                'url' => 'http://sonarr.fixture/api/v3/series/1',
                'query' => [],
            ],
            'response' => [
                'status' => 200,
                'headers' => [],
                'body' => ['id' => 1, 'path' => '/fixtures/media/Series/Show'],
            ],
        ];
    }
}
