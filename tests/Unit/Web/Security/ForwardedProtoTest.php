<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\ForwardedProto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `X-Forwarded-Proto` gets the same treatment `X-Forwarded-For` has always had.
 *
 * docs/SECURITY.md states one rule for the whole app: a forwarded header is believed
 * only when the peer itself matches `security_trusted_proxies`. {@see
 * \App\Web\Security\ClientAddress} applied it; the scheme check did not. It lived as two
 * byte-identical private copies (WebKernel and MercureSubscriberCookie) that believed the
 * header from anyone. These cases pin the rule and, just as importantly, pin the one
 * documented exception so it cannot spread.
 */
final class ForwardedProtoTest extends TestCase
{
    /**
     * Direct TLS is decided before the header is ever consulted.
     *
     * @param array<string, mixed> $server
     */
    #[DataProvider('directTlsServers')]
    public function testTlsTerminatedHereIsHttpsWhateverTheHeaderSays(array $server): void
    {
        self::assertTrue(ForwardedProto::isHttps($server, []));
        self::assertTrue(ForwardedProto::isHttpsBeforeTrustPolicyIsReadable($server));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function directTlsServers(): array
    {
        return [
            'HTTPS=on'                => [['HTTPS' => 'on', 'HTTP_X_FORWARDED_PROTO' => 'http']],
            'HTTPS=1'                 => [['HTTPS' => '1']],
            'REQUEST_SCHEME=https'    => [['REQUEST_SCHEME' => 'https', 'HTTP_X_FORWARDED_PROTO' => 'http']],
        ];
    }

    /** `HTTPS=off` is what a non-TLS SAPI sets, and it must not read as "present". */
    public function testHttpsOffIsNotTls(): void
    {
        self::assertFalse(ForwardedProto::isHttps(['HTTPS' => 'off'], []));
    }

    /**
     * The finding this class closes: with no trusted proxies configured. The shipped
     * default. The header is worth nothing, from any peer.
     */
    public function testTheForwardedHeaderIsIgnoredWithNoTrustedProxies(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        self::assertFalse(ForwardedProto::isHttps($server, []));
    }

    /** And it stays worth nothing when the peer is simply not one of the trusted ones. */
    public function testTheForwardedHeaderIsIgnoredFromAnUntrustedPeer(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        self::assertFalse(ForwardedProto::isHttps($server, ['10.0.0.0/8']));
    }

    /** A real terminating proxy, listed, is believed. The case the header exists for. */
    public function testTheForwardedHeaderIsBelievedFromATrustedProxy(): void
    {
        $server = ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        self::assertTrue(ForwardedProto::isHttps($server, ['10.0.0.0/8']));
    }

    /** A trusted proxy that reports plain http is believed in that direction too. */
    public function testATrustedProxyReportingHttpIsNotHttps(): void
    {
        $server = ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http'];

        self::assertFalse(ForwardedProto::isHttps($server, ['10.0.0.0/8']));
    }

    /**
     * Chained proxies each append the scheme they received, so the LEFT-most hop is the
     * one the browser actually spoke. This is the opposite end from `X-Forwarded-For`,
     * where the left-hand entries are the forgeable half. Worth a case of its own,
     * because copying the address rule here would silently read the wrong hop.
     */
    public function testTheLeftMostHopIsTheBrowsersScheme(): void
    {
        $trusted = ['10.0.0.0/8'];

        self::assertTrue(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https, http'],
            $trusted,
        ));
        self::assertFalse(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http, https'],
            $trusted,
        ));
    }

    /** A trusted proxy that sends only RFC 7239 `Forwarded` reports the scheme with `proto=`. */
    public function testATrustedProxysForwardedProtoIsBelieved(): void
    {
        $trusted = ['10.0.0.0/8'];

        self::assertTrue(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=https'], $trusted));
        self::assertTrue(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'Proto="HTTPS";for=203.0.113.9'], $trusted));
        self::assertFalse(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=http'], $trusted));
        self::assertFalse(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=http, for=10.1.2.4;proto=https'], $trusted));
        self::assertFalse(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=httpsx'], $trusted));
        self::assertFalse(ForwardedProto::isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_FORWARDED' => 'proto=https'], $trusted));
    }

    /** `X-Forwarded-Proto` decides when a proxy sends both headers. */
    public function testXForwardedProtoDecidesOverForwarded(): void
    {
        self::assertFalse(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_FORWARDED' => 'proto=https'],
            ['10.0.0.0/8'],
        ));
    }

    /** Case and padding are the proxy's business, not ours. */
    public function testTheSchemeComparisonIgnoresCaseAndSpacing(): void
    {
        self::assertTrue(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => '  HTTPS '],
            ['10.0.0.0/8'],
        ));
    }

    /** An empty or absent header decides nothing. */
    public function testAnAbsentHeaderIsNotHttps(): void
    {
        self::assertFalse(ForwardedProto::isHttps(['REMOTE_ADDR' => '10.1.2.3'], ['10.0.0.0/8']));
        self::assertFalse(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => '   '],
            ['10.0.0.0/8'],
        ));
    }

    /**
     * The documented exception, pinned so it stays an exception.
     *
     * `WebKernel::applySessionCookiePolicy()` runs before `Config` exists, so it cannot
     * ask whether the peer is a trusted proxy and keeps the pre-hardening answer. If this
     * ever needs changing, the session cookie behind a TLS-terminating proxy is what
     * changes with it.
     */
    public function testThePreBootVariantStillBelievesTheHeader(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        self::assertTrue(ForwardedProto::isHttpsBeforeTrustPolicyIsReadable($server));
        self::assertFalse(ForwardedProto::isHttps($server, []), 'The gated entry point must not follow it.');
    }

    /** It is only an exception about the header. With none present it agrees. */
    public function testThePreBootVariantAgreesWhenNoHeaderIsPresent(): void
    {
        self::assertFalse(ForwardedProto::isHttpsBeforeTrustPolicyIsReadable(['REMOTE_ADDR' => '10.1.2.3']));
    }

    /**
     * The exception has exactly one caller, and this is what makes that claim true rather
     * than merely written down.
     *
     * The case above pins the *behavior* of `isHttpsBeforeTrustPolicyIsReadable()`. That
     * it still believes the header. It says nothing about how many places call it, so a
     * second caller could adopt the ungated answer for a decision that does not have the
     * session cookie's bounded residual, and every behavioral case here would still pass.
     * That silent spread is precisely what {@see ForwardedProto}'s docblock warns about,
     * so the structural half has to be asserted structurally: scan `src/` and require the
     * only mentions to be the declaration and the one caller it is declared for.
     *
     * A new caller fails here with the file that added it named. If it genuinely cannot
     * read `Config` either, add it below WITH the reason it cannot and what its residual
     * is. The same bargain RouteCsrfCoverageTest's EXEMPT list makes.
     */
    public function testThePreBootVariantHasExactlyOneCaller(): void
    {
        $allowed = [
            // The declaration itself.
            'src/Web/Security/ForwardedProto.php',
            // StartupFailurePage::response(), the page web/index.php shows when the kernel
            // threw before it could answer. Config may be the thing that failed, so the
            // trust list is not readable. The residual is a forged header adding
            // Strict-Transport-Security to an error page, which a browser ignores over HTTP.
            'src/Web/Services/StartupFailurePage.php',
            // WebKernel::isHttpsRequest(), called from applySessionCookiePolicy() inside
            // ensureSessionStarted(). Before Bootstrap::initialize(), so Config and
            // security_trusted_proxies do not exist yet.
            'src/Web/WebKernel.php',
        ];

        $found = [];
        foreach ($this->phpFilesUnderApp() as $path) {
            $source = file_get_contents($path);
            if ($source !== false && str_contains($source, 'isHttpsBeforeTrustPolicyIsReadable(')) {
                $found[] = $path;
            }
        }
        sort($found);

        self::assertSame(
            $allowed,
            $found,
            "ForwardedProto::isHttpsBeforeTrustPolicyIsReadable() is the ungated reader of "
            . "X-Forwarded-Proto and exists for ONE caller that cannot consult "
            . "security_trusted_proxies. Anything else asking this question must call "
            . "isHttps() and pass the real trusted-proxy list. If a new caller genuinely "
            . "cannot, add it to this test with the reason and its residual, in the same "
            . "commit.",
        );
    }

    /**
     * Every `.php` file under `src/`, as forward-slashed repo-relative paths.
     *
     * Rooted on this file's location rather than the working directory, so the scan finds
     * the tree it is testing whichever directory PHPUnit was started from. A scan that
     * silently walks nothing is a test that reports clean.
     *
     * @return list<string>
     */
    private function phpFilesUnderApp(): array
    {
        $repoRoot = dirname(__DIR__, 4);
        $appDir = $repoRoot . '/src';

        self::assertDirectoryExists($appDir, 'The src/ tree must be where this test expects it.');

        $files = [];
        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = 'src/' . str_replace(
                    '\\',
                    '/',
                    substr($file->getPathname(), strlen($appDir) + 1),
                );
            }
        }

        self::assertGreaterThan(
            300,
            count($files),
            'The src/ scan found almost nothing — it has stopped reading the source tree.',
        );

        return $files;
    }

    /**
     * A peer address that cannot be parsed matches no CIDR, so the header is not believed.
     * "I could not tell" has to mean no, the same way it does in {@see
     * \App\Web\Security\ClientAddress::isLocal()}.
     */
    public function testAnUnparseablePeerIsNotATrustedProxy(): void
    {
        self::assertFalse(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => 'not-an-address', 'HTTP_X_FORWARDED_PROTO' => 'https'],
            ['10.0.0.0/8'],
        ));
        self::assertFalse(ForwardedProto::isHttps(
            ['HTTP_X_FORWARDED_PROTO' => 'https'],
            ['10.0.0.0/8'],
        ));
    }
    /**
     * IIS spells it `off`, and it also spells it `Off`. The check is `!== 'off'`, so
     * without the lowercasing a capitalized "no TLS here" reads as TLS. And this class
     * decides the `Secure` attribute on the session cookie. Marking the cookie Secure on
     * a plain-HTTP deployment makes the browser refuse to send it back: the sign-in
     * succeeds, the next request arrives anonymous, and the login page loops forever.
     *
     * Kills `ForwardedProto.php:96:UnwrapStrToLower`.
     */
    public function testACapitalizedHttpsOffIsStillOff(): void
    {
        self::assertFalse(ForwardedProto::isHttps(['HTTPS' => 'Off'], []));
        self::assertFalse(ForwardedProto::isHttps(['HTTPS' => 'OFF'], []));
        self::assertTrue(ForwardedProto::isHttps(['HTTPS' => 'On'], []), 'Anything not "off" is on.');
    }

    /**
     * The other spelling, in the other direction: `REQUEST_SCHEME` is compared against
     * the literal `https`, so a SAPI that reports `HTTPS` loses the Secure attribute on
     * a connection that genuinely has TLS.
     *
     * Kills `ForwardedProto.php:101:UnwrapStrToLower`.
     */
    public function testACapitalizedRequestSchemeIsStillHttps(): void
    {
        self::assertTrue(ForwardedProto::isHttps(['REQUEST_SCHEME' => 'HTTPS'], []));
    }

    /**
     * A chained proxy deployment sends `X-Forwarded-Proto: https, http`, and proxies
     * pad the separator as often as not. The left-most hop is the one the browser
     * spoke; reading it with its trailing space attached compares `"https "` against
     * `"https"` and quietly demotes an HTTPS deployment to plain HTTP.
     *
     * Kills `ForwardedProto.php:134:UnwrapTrim`.
     */
    public function testAPaddedFirstHopInAChainIsStillHttps(): void
    {
        self::assertTrue(ForwardedProto::isHttps(
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https , http'],
            ['10.0.0.0/8'],
        ));
    }

}
