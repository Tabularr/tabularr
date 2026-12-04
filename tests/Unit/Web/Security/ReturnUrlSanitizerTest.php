<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\ReturnUrlSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Open-redirect protection for the login page's `returnUrl`.
 *
 * The attack it prevents: a link that genuinely points at this app
 * (`/login?returnUrl=https://evil.tld`) but lands the user somewhere else the moment
 * they finish typing their password. The classic credential-phishing hand-off. The
 * only safe rule is "a relative path on this origin, or nothing".
 */
final class ReturnUrlSanitizerTest extends TestCase
{
    private ReturnUrlSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new ReturnUrlSanitizer();
    }

    /** @return array<string, array{string|null, string}> */
    public static function rejectedProvider(): array
    {
        return [
            'absolute https'            => ['https://evil.tld/path', '/'],
            'absolute http'             => ['http://evil.tld', '/'],
            'protocol relative'         => ['//evil.tld/path', '/'],
            'backslash protocol'        => ['/\\evil.tld', '/'],
            'double backslash'          => ['\\\\evil.tld', '/'],
            'backslash anywhere'        => ['/media\\..\\etc', '/'],
            'javascript scheme'         => ['javascript:alert(1)', '/'],
            'data scheme'               => ['data:text/html,<script>', '/'],
            'colon in first segment'    => ['/evil.tld:8080/x', '/'],
            'not rooted'                => ['media/browse', '/'],
            'empty'                     => ['', '/'],
            'whitespace only'           => ['   ', '/'],
            'null'                      => [null, '/'],
            'newline injection'         => ["/media\nSet-Cookie: x=1", '/'],
            'carriage return'           => ["/media\r\nLocation: https://evil.tld", '/'],
            'null byte'                 => ["/media\x00", '/'],
            // Bouncing back to the auth endpoints is a loop / instant sign-out.
            'login loop'                => ['/login', '/'],
            'login loop with query'     => ['/login?returnUrl=%2F', '/'],
            'logout after login'        => ['/logout', '/'],
            'logout trailing slash'     => ['/logout/', '/'],
            'login uppercase'           => ['/LOGIN', '/'],
        ];
    }

    #[DataProvider('rejectedProvider')]
    public function testUnsafeInputFallsBackToRoot(?string $candidate, string $expected): void
    {
        self::assertSame($expected, $this->sanitizer->sanitize($candidate));
    }

    /** @return list<array{string}> */
    public static function acceptedProvider(): array
    {
        return [
            ['/'],
            ['/media'],
            ['/settings/security'],
            ['/media?path=%2Fmnt%2Fmedia&view=tree'],
            ['/title/123/detail'],
            // A query value that merely looks absolute is fine. It is not the target.
            ['/media?next=https%3A%2F%2Fexample.com'],
            ['/media#anchor'],
        ];
    }

    /**
     * The legitimate deep links must survive intact. A sanitizer that rejects
     * everything is "safe" and useless, and would silently drop people on the home
     * page after every sign-in.
     */
    #[DataProvider('acceptedProvider')]
    public function testSafeRelativePathsSurviveUnchanged(string $candidate): void
    {
        self::assertSame($candidate, $this->sanitizer->sanitize($candidate));
    }

    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        self::assertSame('/media', $this->sanitizer->sanitize('  /media  '));
    }

    /**
     * The colon check is scoped to the FIRST PATH SEGMENT, and the scope is the point.
     *
     * `explode('/', ltrim($path, '/'), 2)[0]` isolates the segment a parser could read
     * as a scheme. Drop the limit to 1 and the "segment" becomes the whole path, so
     * `/title/12:30/detail` is refused for a colon three segments deep, and the user
     * lands on the dashboard after signing in with no hint why.
     *
     * The check reads the path, not the whole URL. Running it on the URL including the
     * query refused `?filter=added:today` too. Every accepted case in
     * {@see acceptedProvider()} percent-encodes its colons.
     *
     * Kills `ReturnUrlSanitizer.php:69:DecrementInteger`.
     */
    public function testAColonAfterTheFirstSegmentIsNotAScheme(): void
    {
        $sanitizer = new ReturnUrlSanitizer();

        self::assertSame('/media?filter=added:today', $sanitizer->sanitize('/media?filter=added:today'));
        self::assertSame('/media/12:30', $sanitizer->sanitize('/media/12:30'));

        // ...while the first segment still is one.
        self::assertSame('/', $sanitizer->sanitize('/javascript:alert(1)'));
    }

}
