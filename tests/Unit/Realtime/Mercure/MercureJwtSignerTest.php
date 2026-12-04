<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Config\Deployment\MercureHubIdentity;
use App\Realtime\Mercure\MercureJwtSigner;
use App\Realtime\Mercure\MercureTopics;
use PHPUnit\Framework\TestCase;

/**
 * The single Mercure token minter.
 *
 * These tests verify the signature the way the *hub* will: recompute the HMAC over
 * `header.payload` with the configured key and compare. That is the only check
 * available on the development host (no runnable Caddy here), and it is the one that matters.
 * A token the hub rejects means real-time updates silently stop.
 */
final class MercureJwtSignerTest extends TestCase
{
    private const string KEY = 'test-subscriber-key';

    /** @return array{array<string, mixed>, array<string, mixed>, string} */
    private function parse(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts, 'A JWT is three dot-separated segments.');
        // Named locals rather than indexing inline: assertCount() does not narrow the
        // array's shape for static analysis, so the tuple has to be built explicitly.
        [$headerSegment, $payloadSegment, $signature] = $parts;

        return [$this->decodeSegment($headerSegment), $this->decodeSegment($payloadSegment), $signature];
    }

    /** @return array<string, mixed> */
    private function decodeSegment(string $segment): array
    {
        $json = base64_decode(strtr($segment, '-_', '+/'), true);
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);

        $claims = [];
        foreach ($decoded as $key => $value) {
            $claims[(string) $key] = $value;
        }

        return $claims;
    }

    private function expectedSignature(string $jwt, string $key): string
    {
        [$header, $payload] = explode('.', $jwt, 3);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $payload, $key, true)), '+/', '-_'), '=');
    }

    public function testSubscriberTokenVerifiesAgainstItsKey(): void
    {
        $jwt = MercureJwtSigner::signSubscriber(self::KEY);
        [, , $signature] = $this->parse($jwt);

        self::assertTrue(
            hash_equals($this->expectedSignature($jwt, self::KEY), $signature),
            'The hub recomputes this HMAC; if it does not match, every subscription 401s.',
        );
    }

    public function testATokenDoesNotVerifyUnderTheWrongKey(): void
    {
        $jwt = MercureJwtSigner::signSubscriber(self::KEY);
        [, , $signature] = $this->parse($jwt);

        self::assertFalse(hash_equals($this->expectedSignature($jwt, 'a-different-key'), $signature));
    }

    /** Mercure 1 refuses a token whose `typ` is not `at+jwt` with a 401. */
    public function testHeaderDeclaresAnAccessTokenSignedWithHs256(): void
    {
        [$header] = $this->parse(MercureJwtSigner::signSubscriber(self::KEY));

        self::assertSame(['typ' => 'at+jwt', 'alg' => 'HS256'], $header);
    }

    /** The hub refuses a token whose issuer or audience differs from its own. */
    public function testATokenNamesTheHubsIssuerAndAudience(): void
    {
        [, $payload] = $this->parse(MercureJwtSigner::signPublisher(self::KEY));

        self::assertSame(MercureHubIdentity::ISSUER, $payload['iss']);
        self::assertSame(MercureHubIdentity::RESOURCE_IDENTIFIER, $payload['aud']);
        self::assertArrayNotHasKey('mercure', $payload, 'The 0.x claim is gone.');
    }

    public function testSubscriberAndPublisherGrantsDiffer(): void
    {
        [, $subscriber] = $this->parse(MercureJwtSigner::signSubscriber(self::KEY));
        [, $publisher] = $this->parse(MercureJwtSigner::signPublisher(self::KEY));

        self::assertSame([$this->detail('subscribe', ['*'])], $subscriber['authorization_details']);
        self::assertSame([$this->detail('publish', ['*'])], $publisher['authorization_details']);
    }

    public function testTopicsAreCarriedIntoTheGrantAsExactMatches(): void
    {
        $topics = [MercureTopics::tasks(), MercureTopics::mem()];
        [, $payload] = $this->parse(MercureJwtSigner::signSubscriber(self::KEY, $topics));

        self::assertSame([$this->detail('subscribe', $topics)], $payload['authorization_details']);
    }

    /**
     * @param list<string> $topics
     * @return array<string, mixed>
     */
    private function detail(string $action, array $topics): array
    {
        return [
            'type'    => MercureHubIdentity::AUTHORIZATION_DETAIL_TYPE,
            'actions' => [$action],
            'topics'  => array_map(static fn(string $topic): array => ['match' => $topic], $topics),
        ];
    }

    /**
     * `nbf` is backdated a couple of seconds. Without that slack a hub whose clock is
     * a second behind rejects a token the instant it is minted. An intermittent,
     * maddening failure.
     */
    public function testNotBeforeIsBackdatedAndExpiryHonorsTheTtl(): void
    {
        $before = time();
        [, $payload] = $this->parse(MercureJwtSigner::signSubscriber(self::KEY, ['*'], 120));

        self::assertLessThan($payload['iat'], $payload['nbf'], 'nbf must allow for clock skew.');
        self::assertLessThanOrEqual(time(), $payload['nbf']);
        self::assertGreaterThanOrEqual($before + 120, $payload['exp']);
    }

    /**
     * A blank key means "this feature is not configured". Callers treat '' as skip;
     * returning a garbage token instead would turn a clean skip into a hub-side 401.
     */
    public function testABlankKeyYieldsAnEmptyToken(): void
    {
        self::assertSame('', MercureJwtSigner::signSubscriber(''));
        self::assertSame('', MercureJwtSigner::signPublisher('   '));
    }

    /** The hub refuses a grant with no topics, so none is minted. */
    public function testAnEmptyTopicListYieldsAnEmptyToken(): void
    {
        self::assertSame('', MercureJwtSigner::signPublisher(self::KEY, []));
    }

    public function testBase64UrlEncodingIsUrlSafeAndUnpadded(): void
    {
        $encoded = MercureJwtSigner::base64UrlEncode(random_bytes(64));

        self::assertStringNotContainsString('+', $encoded);
        self::assertStringNotContainsString('/', $encoded);
        self::assertStringNotContainsString('=', $encoded);
    }

    /** Token lifetime and clock skew share the issued-at instant. */
    public function testExpiryAndClockSkewAreRelativeToIssuedAt(): void
    {
        [, $payload] = $this->parse(MercureJwtSigner::signPublisher(self::KEY, ['*'], 17));

        self::assertIsInt($payload['iat']);
        self::assertSame($payload['iat'] - 2, $payload['nbf']);
        self::assertSame($payload['iat'] + 17, $payload['exp']);
    }

    /** Whitespace surrounding the configured secret does not change its signature. */
    public function testPaddedKeyUsesTheTrimmedSecret(): void
    {
        $jwt = MercureJwtSigner::signPublisher('  ' . self::KEY . "\t");
        [, , $signature] = $this->parse($jwt);

        self::assertSame($this->expectedSignature($jwt, self::KEY), $signature);
        self::assertSame('-_8', MercureJwtSigner::base64UrlEncode("\xFB\xFF"));
        self::assertSame('', MercureJwtSigner::base64UrlEncode(''));
    }
}
