<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\IpRange;
use PHPUnit\Framework\TestCase;

/**
 * "Is this URL host the machine itself?" must be answered in exactly one place.
 *
 * It was answered in four, all spelled `in_array($host, ['localhost', '127.0.0.1',
 * '::1'], true) || str_starts_with($host, '127.')`. Two of them in the same class.
 * All four were wrong in the same two ways, because they were copies of each other:
 *
 *  - parse_url() returns an IPv6 host WITH its brackets, so `http://[::1]:3000/` gave
 *    the host `[::1]`, which matched nothing. The RFC-3986-correct spelling of an IPv6
 *    URL was the one spelling none of the copies recognized.
 *  - `str_starts_with($host, '127.')` is a string prefix test on a *hostname*, so the
 *    registrable domain `127.example.com` was classified as loopback.
 *
 * Neither raises an error. They change a branch. Proxy bypass, host canonicalisation,
 * whether a subscribe URL is collapsed to a same-origin path. And the wrong branch
 * still produces a page that renders.
 *
 * This test does not re-check the classification (that is
 * {@see \Tests\Unit\Core\Net\IpRangeTest}); it checks that the copies have not come
 * back. Grepping source is a blunt instrument, but the failure mode here is literally
 * someone writing the list out again rather than importing it.
 */
final class LoopbackHostAuthorityTest extends TestCase
{
    /**
     * A PHP array literal whose first element is 'localhost'. The shape every copy
     * had. Deliberately NOT matched: `CURLOPT_NOPROXY, 'localhost,127.0.0.1,::1'`,
     * which is a value handed to curl rather than a decision being made, and so is
     * not a competing authority.
     */
    private const string INLINE_LIST_PATTERN = "/\[\s*'localhost'\s*,/";

    /** The prefix test that made `127.example.com` loopback. */
    private const string PREFIX_TEST_PATTERN = "/str_starts_with\([^)]*,\s*'127\.'\s*\)/";

    public function testNoClassOutsideIpRangeWritesOutTheLoopbackHostList(): void
    {
        $offenders = [];
        $scanned = 0;

        foreach ($this->phpSources() as $path) {
            $scanned++;
            $source = file_get_contents($path);
            self::assertIsString($source, 'Could not read ' . $path);

            if (preg_match(self::INLINE_LIST_PATTERN, $source) === 1) {
                $offenders[] = $this->relative($path) . " — writes out the loopback host list";
            }
            if (preg_match(self::PREFIX_TEST_PATTERN, $source) === 1) {
                $offenders[] = $this->relative($path) . " — prefix-tests a host against '127.'";
            }
        }

        // The floor. If the glob broke, every assertion below would pass against nothing.
        self::assertGreaterThan(300, $scanned, 'The source scan collapsed; it found almost no files.');

        self::assertSame(
            [],
            $offenders,
            "Loopback-host classification belongs to IpRange::isLoopbackHost(). A second copy "
            . "does not fail loudly — it takes a different branch for bracketed IPv6 or for a "
            . "hostname beginning \"127.\", and the page still renders.\n  "
            . implode("\n  ", $offenders),
        );
    }

    /**
     * The positive control. Without it, a scan that silently matched nothing anywhere.
     * a broken regex, say. Would report the codebase clean.
     */
    public function testThePatternsDoMatchTheCodeTheyDescribe(): void
    {
        self::assertSame(1, preg_match(
            self::INLINE_LIST_PATTERN,
            "in_array(\$host, ['localhost', '127.0.0.1', '::1'], true)",
        ), 'The inline-list pattern no longer matches the code it was written for.');

        self::assertSame(1, preg_match(
            self::PREFIX_TEST_PATTERN,
            "str_starts_with(\$host, '127.')",
        ), 'The prefix-test pattern no longer matches the code it was written for.');

        // ...and do not match the curl option string, which is not a classification.
        self::assertSame(0, preg_match(
            self::INLINE_LIST_PATTERN,
            "curl_setopt(\$ch, CURLOPT_NOPROXY, 'localhost,127.0.0.1,::1');",
        ), 'The pattern now flags the CURLOPT_NOPROXY value, which is not a decision.');
    }

    /**
     * The authority itself must still be reachable and still answer the two questions
     * the copies got wrong. Otherwise "no copies exist" would be true of a codebase
     * that had simply deleted the behavior.
     */
    public function testTheAuthorityStillHandlesWhatTheCopiesGotWrong(): void
    {
        self::assertTrue(IpRange::isLoopbackHost('[::1]'));
        self::assertFalse(IpRange::isLoopbackHost('127.example.com'));
    }

    /**
     * Every PHP file under src/ except the authority's own.
     *
     * @return list<string>
     */
    private function phpSources(): array
    {
        $root = dirname(__DIR__, 4) . '/src';
        $authority = $root . DIRECTORY_SEPARATOR . 'Core' . DIRECTORY_SEPARATOR . 'Net'
            . DIRECTORY_SEPARATOR . 'IpRange.php';

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || $entry->getExtension() !== 'php') {
                continue;
            }
            $path = $entry->getPathname();
            if ($path === $authority) {
                continue;
            }
            $files[] = $path;
        }

        sort($files);

        return $files;
    }

    private function relative(string $path): string
    {
        $root = dirname(__DIR__, 4);

        return str_replace('\\', '/', str_starts_with($path, $root) ? substr($path, strlen($root) + 1) : $path);
    }
}
