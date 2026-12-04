<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\SiteApp;

/**
 * The path the three websites read from an address is the address's own path and nothing else.
 *
 * tabularr.com, presets.tabularr.com, and feedback.tabularr.com share {@see Request::path()} and
 * compare its answer with their routes as text, so an address reaches a route only when its
 * path, with the slashes at its start read as one, is that route. A part that looks like a
 * host name, a backslash, an encoded slash, a `#`, and a dot segment all stay in the path as
 * they came, where they match no route, and only a `?` ends the path.
 */
final class SiteRequestPathTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    #[DataProvider('addresses')]
    public function testThePathIsTheAddressBeforeItsQueryWithOneSlashAtItsStart(string $address, string $path): void
    {
        self::assertSame($path, Request::path($address));
    }

    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        yield 'the home page' => ['/', '/'];
        yield 'an empty address' => ['', '/'];
        yield 'a query' => ['/search?q=scan', '/search'];
        yield 'a query that holds a path' => ['/?/inbox', '/'];
        yield 'a query at the start' => ['?/inbox', '/'];
        yield 'two slashes' => ['//inbox', '/inbox'];
        yield 'three slashes' => ['///inbox/1?x=1', '/inbox/1'];
        yield 'only slashes' => ['////', '/'];
        yield 'a part that looks like a host' => ['//evil.example/inbox', '/evil.example/inbox'];
        yield 'a host with a port' => ['//evil.example:443/inbox', '/evil.example:443/inbox'];
        yield 'a host with a user' => ['//inbox@evil.example/inbox', '/inbox@evil.example/inbox'];
        yield 'a whole address' => ['https://evil.example/inbox', '/https://evil.example/inbox'];
        yield 'a backslash' => ['/\\inbox', '/\\inbox'];
        yield 'backslashes at the start' => ['\\\\evil.example\\inbox', '/\\\\evil.example\\inbox'];
        yield 'an encoded slash' => ['/%2Finbox', '/%2Finbox'];
        yield 'encoded slashes at the start' => ['%2F%2Finbox', '/%2F%2Finbox'];
        yield 'an encoded backslash' => ['/%5Cinbox', '/%5Cinbox'];
        yield 'a hash at the start' => ['#/inbox', '/#/inbox'];
        yield 'a hash after the first slash' => ['/#/inbox', '/#/inbox'];
        yield 'a hash after a route' => ['/inbox#x', '/inbox#x'];
        yield 'a dot segment' => ['/x/../inbox', '/x/../inbox'];
        yield 'slashes inside' => ['/inbox//1', '/inbox//1'];
        yield 'a slash at the end' => ['/inbox/', '/inbox/'];
        yield 'a NUL' => ["/inbox\0", "/inbox\0"];
        yield 'a line break' => ["/inbox\n", "/inbox\n"];
        yield 'a space at the start' => [' /inbox', '/ /inbox'];
    }

    /**
     * No address that differs from a page's own address in more than the slashes at its start
     * and its query shows that page, and none sends a visitor to another website.
     */
    public function testAnAddressThatIsNotAPagesOwnShowsNoPage(): void
    {
        $app = new SiteApp(self::SITE, SiteData::load(self::SITE));
        $page = $app->handle(new Request('GET', Request::path('//about?x=1')));
        self::assertSame(200, $page->status);

        foreach (['//evil.example/about', 'https://evil.example/about', '/\\about', '\\about', '/%2Fabout', '/#/about', '/about#x', '/x/../about', '/about//', "/about\0", ' /about', '//evil.example/', '/\\evil.example/', '//evil.example//'] as $address) {
            $response = $app->handle(new Request('GET', Request::path($address)));

            self::assertContains($response->status, [301, 404], $address);
            self::assertNotSame($page->body, $response->body, $address);
            $location = $response->headers['Location'] ?? '/';
            self::assertSame(1, preg_match('~\A/(?![/\\\\])~', $location), $address . ' leads to ' . $location);
        }
    }
}
