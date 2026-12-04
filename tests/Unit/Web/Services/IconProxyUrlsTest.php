<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\IconProxyUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The constraint on what reaches a catalog, and the two addresses built from it.
 *
 * The proxy's safety is this class rather than the controller: an upstream address is a
 * template with two constrained slots, so a request cannot name a host, a scheme, a port
 * or a path of its own. Everything here is that property.
 */
final class IconProxyUrlsTest extends TestCase
{
    public function testAnIconifyIconIsAddressedOnThisOrigin(): void
    {
        self::assertSame('/ui/icons/iconify/mdi/movie', IconProxyUrls::iconify('mdi', 'movie'));
    }

    public function testASelfhstIconIsAddressedOnThisOrigin(): void
    {
        self::assertSame('/ui/icons/selfhst/sonarr', IconProxyUrls::selfhst('sonarr'));
    }

    public function testNoAddressThisClassBuildsNamesAnOrigin(): void
    {
        $paths = [
            IconProxyUrls::iconify('mdi', 'movie'),
            IconProxyUrls::selfhst('sonarr'),
            IconProxyUrls::search(),
        ];

        foreach ($paths as $path) {
            self::assertStringStartsWith('/ui/icons/', $path);
            self::assertStringNotContainsString('//', $path, 'a path the browser would read as an origin');
        }
    }

    /** A collection the picker does not search is a catalog nobody decided to fetch. */
    public function testACollectionOutsideTheListIsRefused(): void
    {
        self::assertSame('', IconProxyUrls::iconify('emojione', 'cat'));
        self::assertSame('', IconProxyUrls::iconifyUpstream('emojione', 'cat'));
    }

    public function testEveryListedCollectionIsAccepted(): void
    {
        foreach (IconProxyUrls::COLLECTIONS as $collection) {
            self::assertNotSame('', IconProxyUrls::iconify($collection, 'movie'), $collection);
            self::assertNotSame('', IconProxyUrls::iconifyUpstream($collection, 'movie'), $collection);
        }
    }

    /**
     * The upstream address is the template and the name is the only thing in it.
     *
     * A name that passed {@see IconProxyUrls::isName()} cannot carry a `/`, a `:`, a `?`
     * or a `#`, so the host, the scheme and the path of the address are fixed before any
     * request is read.
     */
    public function testTheUpstreamAddressesAreTheTwoCatalogs(): void
    {
        self::assertSame(
            'https://api.iconify.design/mdi/movie.svg',
            IconProxyUrls::iconifyUpstream('mdi', 'movie'),
        );
        self::assertSame(
            'https://cdn.jsdelivr.net/gh/selfhst/icons/png/sonarr.png',
            IconProxyUrls::selfhstUpstream('sonarr'),
        );
    }

    public function testTheSearchAddressCarriesTheQueryEncodedAndThisAppsCollections(): void
    {
        $url = IconProxyUrls::searchUpstream('play & pause', 32, ['mdi', 'tabler']);

        self::assertStringStartsWith('https://api.iconify.design/search?', $url);
        self::assertStringContainsString('query=play%20%26%20pause', $url);
        self::assertStringContainsString('limit=32', $url);
        self::assertStringContainsString('prefixes=mdi%2Ctabler', $url);
    }

    #[DataProvider('namesThatAreNames')]
    public function testACatalogNameIsAccepted(string $name): void
    {
        self::assertTrue(IconProxyUrls::isName($name));
    }

    /** @return iterable<string, array{0: string}> */
    public static function namesThatAreNames(): iterable
    {
        yield 'one word' => ['movie'];
        yield 'hyphenated' => ['file-video-outline'];
        yield 'with a digit' => ['h264'];
        yield 'with a dot' => ['node.js'];
        yield 'with an underscore' => ['plex_server'];
    }

    /**
     * Each of these is a way to leave the address the template builds.
     *
     * The traversal and the absolute URL are the two that matter. A `/` would make the
     * name a path segment of its own, and a `:` would let it open with a scheme.
     */
    #[DataProvider('namesThatAreNot')]
    public function testAnythingElseIsRefused(string $name): void
    {
        self::assertFalse(IconProxyUrls::isName($name));
        self::assertSame('', IconProxyUrls::selfhst($name));
        self::assertSame('', IconProxyUrls::selfhstUpstream($name));
        self::assertSame('', IconProxyUrls::iconify('mdi', $name));
        self::assertSame('', IconProxyUrls::iconifyUpstream('mdi', $name));
    }

    /** @return iterable<string, array{0: string}> */
    public static function namesThatAreNot(): iterable
    {
        yield 'empty' => [''];
        yield 'a traversal' => ['../../etc/passwd'];
        yield 'a bare parent' => ['..'];
        yield 'a path segment' => ['a/b'];
        yield 'a backslash' => ['a\\b'];
        yield 'an absolute url' => ['https://example.test/x.png'];
        yield 'a scheme only' => ['data:text/html,x'];
        yield 'a query' => ['movie?x=1'];
        yield 'a fragment' => ['movie#x'];
        yield 'a space' => ['two words'];
        yield 'an attribute break' => ['x" onerror="alert(1)'];
        yield 'uppercase' => ['Movie'];
        yield 'leading dash' => ['-movie'];
        yield 'past the length cap' => [str_repeat('a', 65)];
    }

    /** The cap is on the name and the boundary is worth pinning either side. */
    public function testTheLengthCapIsSixtyFour(): void
    {
        self::assertTrue(IconProxyUrls::isName(str_repeat('a', 64)));
        self::assertFalse(IconProxyUrls::isName(str_repeat('a', 65)));
    }
}
