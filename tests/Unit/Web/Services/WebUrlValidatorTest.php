<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\WebUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The connection Web URL check.
 *
 * The failure it was written for: `media-server.example.com`, typed without a scheme, went
 * straight into an `href`, where a browser reads it as a relative path. So "open this
 * movie in Radarr" led to `http://localhost:7676/media-server.example.com/movie/127544`, a
 * route inside this app that does not exist. Nothing complained at the point of entry and
 * the connection test kept passing, because the test uses the address and port and never
 * looks at this field.
 */
final class WebUrlValidatorTest extends TestCase
{
    /** @return list<array{string}> */
    public static function acceptedProvider(): array
    {
        return [
            [''],                                        // optional. Blank falls back to address:port
            ['   '],
            ['http://localhost:8989'],
            ['https://sonarr.example.com'],
            ['https://sonarr.example.com:8989/sonarr'],
            ['HTTPS://SONARR.EXAMPLE.COM'],              // scheme comparison is case-insensitive
            ['http://192.168.1.10:7878'],
            ['http://[2001:db8::1]:8096'],               // parse_url keeps the brackets; a host is a host
        ];
    }

    #[DataProvider('acceptedProvider')]
    public function testAcceptsAUrlABrowserCanFollow(string $url): void
    {
        self::assertNull(WebUrlValidator::problemWith($url), $url . ' should be accepted');
    }

    public function testRejectsABareHostname(): void
    {
        $problem = WebUrlValidator::problemWith('media-server.example.com');

        self::assertNotNull($problem);
        self::assertStringContainsString('http://', $problem);
        // The message hands back the corrected value, because the fix is always this.
        self::assertStringContainsString('https://media-server.example.com', $problem);
    }

    public function testRejectsAHostRelativePath(): void
    {
        self::assertNotNull(WebUrlValidator::problemWith('/sonarr'));
    }

    public function testRejectsASchemeABrowserWillNotOpenAsALink(): void
    {
        $problem = WebUrlValidator::problemWith('ftp://sonarr.example.com');

        self::assertNotNull($problem);
        self::assertStringContainsString('ftp', $problem);
    }

    public function testRejectsASchemeWithNoHost(): void
    {
        // parse_url() rejects this one outright rather than reporting a hostless URL,
        // so it lands on the "not a URL at all" branch. Either message is right; what
        // matters is that a value with nowhere to go is never stored.
        self::assertNotNull(WebUrlValidator::problemWith('https://'));
    }

    /**
     * `https:8989` parses as host "https" on port 8989. No scheme at all. It is the
     * shape a typo produces (a lost `//`), and the missing-scheme message is the right
     * one for it.
     */
    public function testRejectsAMistypedSchemeSeparator(): void
    {
        $problem = WebUrlValidator::problemWith('https:8989');

        self::assertNotNull($problem);
        self::assertStringContainsString('http://', $problem);
    }
}
