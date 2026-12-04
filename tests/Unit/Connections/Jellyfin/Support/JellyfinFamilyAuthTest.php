<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Support;

use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * These assertions are pinned to behavior MEASURED against live servers on 2026-08-08
 * (Jellyfin 12.0.0, Emby 4.9.5.0), not to a preference:
 *
 * - Jellyfin 12.0 removed `X-Emby-Token` and answers 401 to it. Without the
 * `Authorization: MediaBrowser` header every media-server request fails, and it fails
 * QUIETLY. A 401 is counted as a failed page and escalated to a full walk, so the
 * symptom is "the sync got slow", not "the sync broke".
 * - Emby 4.9.5.0 still accepts `X-Emby-Token` (its native scheme) AND the `MediaBrowser`
 * one, and pre-12 Jellyfin accepts both as well, which is why the fallback stays.
 *
 * The exact spelling therefore matters more than it looks: a lowercase scheme, a missing
 * quote or a dropped fallback each re-break one of the two products.
 */
final class JellyfinFamilyAuthTest extends TestCase
{
    private const string TOKEN = 'ffee702940a37264c7b93ea34e3b37f2';

    /**
     * The `Authorization` header is the one Jellyfin 12+ reads; the scheme name is
     * case-sensitive upstream and the token must stay quoted.
     */
    public function testSendsTheMediaBrowserAuthorizationHeaderJellyfin12Requires(): void
    {
        $headers = JellyfinFamilyAuth::headers(self::TOKEN);

        self::assertContains('Authorization: MediaBrowser Token="' . self::TOKEN . '"', $headers);
    }

    /** The pre-12 / Emby fallback rides along. Dropping it re-breaks older servers. */
    public function testStillSendsTheLegacyEmbyTokenHeaderForOlderServers(): void
    {
        $headers = JellyfinFamilyAuth::headers(self::TOKEN);

        self::assertContains('X-Emby-Token: ' . self::TOKEN, $headers);
    }

    /**
     * Order is not incidental: `Authorization` is the authority and is listed first so a
     * server reading only the first credential it recognizes gets the supported one.
     */
    public function testAuthorizationHeaderComesFirst(): void
    {
        $headers = JellyfinFamilyAuth::headers(self::TOKEN);

        self::assertCount(2, $headers);
        self::assertStringStartsWith('Authorization: ', $headers[0]);
    }

    /**
     * An absent key must produce NO credential header at all. `ConnectionTester` depends
     * on this: with no key it probes the unauthenticated `/System/Info/Public` and reports
     * that it could not verify the credential. Sending an empty token instead would turn
     * that honest "unverified" into a 401 it would report as a broken connection.
     */
    #[DataProvider('blankTokens')]
    public function testABlankTokenProducesNoHeaders(string $token): void
    {
        self::assertSame([], JellyfinFamilyAuth::headers($token));
    }

    /** @return array<string, array{string}> */
    public static function blankTokens(): array
    {
        return [
            'empty'      => [''],
            'spaces'     => ['   '],
            'quotes only' => ['""'],
            'newline'    => ["\n"],
        ];
    }

    /**
     * The key is user input (the connections form writes `config.json`), and it is
     * interpolated into raw header lines. A CR/LF would inject headers of the attacker's
     * choosing and a `"` would break out of the `Token="…"` parameter, so both are
     * removed. See the class docblock for why removal beats escaping here.
     */
    public function testStripsCharactersThatWouldInjectOrBreakAHeader(): void
    {
        $headers = JellyfinFamilyAuth::headers("abc\r\nX-Injected: evil\"def");

        self::assertSame([
            'Authorization: MediaBrowser Token="abcX-Injected: evildef"',
            'X-Emby-Token: abcX-Injected: evildef',
        ], $headers);
        foreach ($headers as $header) {
            self::assertStringNotContainsString("\r", $header);
            self::assertStringNotContainsString("\n", $header);
        }
    }

    /** Surrounding whitespace from a pasted key must not reach the wire. */
    public function testTrimsSurroundingWhitespace(): void
    {
        self::assertSame(
            JellyfinFamilyAuth::headers(self::TOKEN),
            JellyfinFamilyAuth::headers('  ' . self::TOKEN . "\t"),
        );
    }
}
