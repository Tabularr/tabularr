<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\SystemCertificateStore;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Tabularr's PHP on Windows trusts the Windows certificate store as well as the shipped
 * `cacert.pem`, so a computer whose antivirus program or network inspects encrypted connections,
 * and which put its own authority into Windows for that, can still reach the feed and the
 * providers, while certificate checks stay on.
 */
final class SystemCertificateStoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function systems(): iterable
    {
        yield 'Windows' => ['Windows', true];
        yield 'Linux' => ['Linux', false];
        yield 'macOS' => ['Darwin', false];
        yield 'BSD' => ['BSD', false];
    }

    /**
     * Only Windows asks libcurl for the system's store, because libcurl with OpenSSL reads it
     * only there and a Linux or macOS install already trusts what its own system trusts through
     * the bundle its package names.
     */
    #[DataProvider('systems')]
    public function testOnlyWindowsTrustsTheSystemStore(string $family, bool $native): void
    {
        self::assertSame($native, (SystemCertificateStore::sslOptions(HostPlatform::fromFamily($family), '') & CURLSSLOPT_NATIVE_CA) !== 0);
    }

    /**
     * A certificate from the Windows store is trusted only when its chain ends at a root, as Windows
     * trusts it. libcurl reads the store's intermediate authorities too, and on its own it trusts a
     * chain that ends at any of them, so a site whose certificate an intermediate in that store
     * issued passed although Windows called its chain partial and refused it. Measured on a Windows
     * 11 lab guest with Tabularr's PHP, 2026-12-03: an intermediate whose root no store held was
     * accepted without this option and refused with it, and a root in the machine's Trusted Root
     * store was accepted either way.
     */
    public function testAWindowsChainHasToEndAtARoot(): void
    {
        self::assertSame(CURLSSLOPT_NATIVE_CA | CURLSSLOPT_NO_PARTIALCHAIN, SystemCertificateStore::sslOptions(HostPlatform::Windows, ''));
        self::assertSame(0, SystemCertificateStore::sslOptions(HostPlatform::fromFamily('Linux'), ''));
    }

    /**
     * Once the ini names the file of trusted roots that deploy\render-php-ini.ps1 writes from the
     * shipped bundle and the Windows root stores alone, libcurl reads no Windows store itself, because
     * it would read the CA stores too, where any program of the same account can put a self-signed
     * certificate without a question, and OpenSSL would trust it as a root while Windows calls it
     * UntrustedRoot. Without that file, such as in a checkout, the store is still read, so a computer
     * whose network inspects encrypted connections still works.
     */
    public function testTheRenderedRootsReplaceLibcurlsOwnReadOfTheStore(): void
    {
        $rendered = 'C:\ProgramData\Tabularr\runtime\php\\' . SystemCertificateStore::TRUSTED_ROOTS_FILE;

        self::assertSame(CURLSSLOPT_NO_PARTIALCHAIN, SystemCertificateStore::sslOptions(HostPlatform::Windows, $rendered));
        self::assertSame(CURLSSLOPT_NATIVE_CA | CURLSSLOPT_NO_PARTIALCHAIN, SystemCertificateStore::sslOptions(HostPlatform::Windows, 'C:\Tabularr\runtime\frankenphp\cacert.pem'));
        self::assertSame(CURLSSLOPT_NATIVE_CA | CURLSSLOPT_NO_PARTIALCHAIN, SystemCertificateStore::sslOptions(HostPlatform::Windows, ''));
        self::assertSame(0, SystemCertificateStore::sslOptions(HostPlatform::fromFamily('Linux'), $rendered));
    }

    public function testThisComputerIsAnsweredByItsOwnFamily(): void
    {
        self::assertSame(SystemCertificateStore::sslOptions(HostPlatform::current()), SystemCertificateStore::sslOptions());
    }

    /**
     * The option is never a way to turn certificate checks off: it only adds authorities, and
     * none of the bits that weaken a check, such as accepting a revoked certificate, is set.
     * CURLSSLOPT_NO_PARTIALCHAIN is not among them, because it makes the check stricter.
     */
    public function testTheOptionsWeakenNoCheck(): void
    {
        $weakening = 0;
        foreach (['CURLSSLOPT_ALLOW_BEAST', 'CURLSSLOPT_NO_REVOKE', 'CURLSSLOPT_REVOKE_BEST_EFFORT', 'CURLSSLOPT_AUTO_CLIENT_CERT'] as $name) {
            $weakening |= defined($name) ? (int) constant($name) : 0;
        }

        self::assertSame(0, SystemCertificateStore::sslOptions(HostPlatform::Windows) & $weakening);
    }

    /**
     * Every cURL handle Tabularr makes carries the option, because a handle without it fails on
     * such a computer while every other request works, which is the hardest failure to find.
     */
    public function testEveryCurlHandleInTheAppTrustsTheSystemStore(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $missing = [];
        $found = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = self::codeWithoutComments((string) file_get_contents($file->getPathname()));
            if (preg_match('/\bcurl_init\s*\(/', $source) !== 1) {
                continue;
            }
            $found++;
            if (!str_contains($source, 'SystemCertificateStore::sslOptions()') || !str_contains($source, 'CURLOPT_SSL_OPTIONS')) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertGreaterThanOrEqual(4, $found, 'The search found almost no cURL handle, so it checks nothing.');
        self::assertSame([], $missing, 'These make a cURL handle without CURLOPT_SSL_OPTIONS from SystemCertificateStore::sslOptions().');
    }

    /**
     * A handle that curl_reset() clears for its next request keeps the trusted roots libcurl read
     * for it, for 24 hours by default, which a lab guest measured on 2026-12-04 with the shipped
     * PHP: a root added to the file was refused on the reused handle and trusted on a new one. So
     * every reused handle sets the read-again interval of {@see SystemCertificateStore::CA_CACHE_SECONDS}.
     * The handle is also replaced once it is that old, because libcurl resumes the TLS session it
     * holds, and a resumed session is not checked against the trusted roots again.
     */
    public function testEveryReusedCurlHandleReadsTheTrustedRootsAgain(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $missing = [];
        $kept = [];
        $found = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = self::codeWithoutComments((string) file_get_contents($file->getPathname()));
            if (preg_match('/\bcurl_reset\s*\(/', $source) !== 1) {
                continue;
            }
            $found++;
            if (!str_contains($source, 'CURLOPT_CA_CACHE_TIMEOUT, SystemCertificateStore::CA_CACHE_SECONDS')) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1);
            }
            if (!str_contains($source, '$now - $this->curlMadeAt < SystemCertificateStore::CA_CACHE_SECONDS')
                || !str_contains($source, '$rootsStamp === $this->curlRootsStamp')
            ) {
                $kept[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertGreaterThanOrEqual(2, $found, 'The search found no reused cURL handle, so it checks nothing.');
        self::assertSame([], $missing, 'These reuse a cURL handle without CURLOPT_CA_CACHE_TIMEOUT from SystemCertificateStore::CA_CACHE_SECONDS.');
        self::assertSame([], $kept, 'These keep a reused cURL handle past SystemCertificateStore::CA_CACHE_SECONDS, or past a new writing of the file of trusted roots, so it resumes a TLS session that is not checked against the trusted roots again.');
    }

    /**
     * The stamp of the file of trusted roots changes when the supervisor writes the file again, so a
     * reused handle that compares it replaces itself within moments of a root being removed from
     * Windows, rather than up to a minute later at its age. Any other bundle has no stamp, because
     * nothing writes it while Tabularr runs.
     */
    public function testTheTrustedRootsStampChangesWhenTheFileIsWrittenAgain(): void
    {
        $file = $this->createTemporaryFile('trusted-roots', SystemCertificateStore::TRUSTED_ROOTS_FILE);
        file_put_contents($file, "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
        $first = SystemCertificateStore::trustedRootsStamp($file);

        self::assertNotSame('', $first);
        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame($first, SystemCertificateStore::trustedRootsStamp(str_replace('/', '\\', $file)), 'A Windows path reads as the same file.');
        }
        self::assertSame($first, SystemCertificateStore::trustedRootsStamp($file), 'A file nobody wrote again keeps its stamp.');

        file_put_contents($file, "-----BEGIN CERTIFICATE-----\nAA\n-----END CERTIFICATE-----\n");
        self::assertNotSame($first, SystemCertificateStore::trustedRootsStamp($file), 'A root removed from the file leaves its stamp as it was.');

        unlink($file);
        self::assertSame('missing', SystemCertificateStore::trustedRootsStamp($file));
        self::assertSame('', SystemCertificateStore::trustedRootsStamp(dirname($file) . '/cacert.pem'), 'A bundle nothing writes again has a stamp.');
        self::assertSame('', SystemCertificateStore::trustedRootsStamp(''));
    }

    /** The source with its comments and docblocks taken out, so a sentence that names curl_init() is no handle. */
    private static function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
