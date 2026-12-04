<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\AsciiHostUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A URL's host reaches libcurl in its ASCII form, and nothing else in the URL changes.
 *
 * The Linux runtime's libcurl has no libidn2, so this conversion is the only one a host
 * typed with accents gets there.
 */
final class AsciiHostUrlTest extends TestCase
{
    #[DataProvider('convertedProvider')]
    public function testAUnicodeHostIsWrittenInItsAsciiForm(string $typed, string $sent): void
    {
        self::assertSame($sent, AsciiHostUrl::of($typed));
    }

    /** @return iterable<string, array{string, string}> */
    public static function convertedProvider(): iterable
    {
        yield 'a host with a port and a path' => ['http://plëx.local:32400/library/sections', 'http://xn--plx-kma.local:32400/library/sections'];
        yield 'capitals fold as UTS #46 maps them' => ['https://MÜNCHEN.Example/api', 'https://xn--mnchen-3ya.example/api'];
        yield 'a sharp s stays, not ss' => ['https://straße.de/', 'https://xn--strae-oqa.de/'];
        yield 'userinfo and query keep their bytes' => ['https://jörg:pässword@bücher.example/x?q=ü', 'https://jörg:pässword@xn--bcher-kva.example/x?q=ü'];
        yield 'a host alone' => ['http://bücher.example', 'http://xn--bcher-kva.example'];
        yield 'a percent-encoded host, which curl decodes' => ['http://pl%C3%ABx.local:32400/', 'http://xn--plx-kma.local:32400/'];
        yield 'an ideographic full stop maps to a dot' => ["http://plëx\u{3002}local/", 'http://xn--plx-kma.local/'];
        yield 'a trailing dot stays' => ['http://plëx.local./', 'http://xn--plx-kma.local./'];
        yield 'the same name later in the URL keeps its bytes' => ['http://plëx.local/?next=http://plëx.local/', 'http://xn--plx-kma.local/?next=http://plëx.local/'];
    }

    #[DataProvider('unchangedProvider')]
    public function testAUrlWhoseHostIsAlreadyAsciiOrInvalidComesBackUnchanged(string $url): void
    {
        self::assertSame($url, AsciiHostUrl::of($url));
    }

    /** @return iterable<string, array{string}> */
    public static function unchangedProvider(): iterable
    {
        yield 'an ASCII URL' => ['https://sonarr.example.com:8989/api/v3/series?apikey=abc'];
        yield 'an ASCII host with a Unicode path' => ['http://192.168.1.10:32400/library/Amélie.mkv'];
        yield 'an IPv6 host with a Unicode query' => ['http://[::1]:7676/search?q=Amélie'];
        yield 'a host ICU refuses' => ["http://a\xFFb.example/"];
        yield 'no host at all' => ['/relative/Amélie'];
        yield 'an IPv6 literal with a Unicode zone' => ['http://[fe80::1%25ëth0]:8989/'];
        yield 'a percent-encoded ASCII host' => ['http://sonarr%2Elan:8989/'];
        yield 'a label longer than DNS allows' => ['http://' . str_repeat('ë', 70) . '.local/'];
        yield 'an empty label' => ['http://ë..local/'];
    }

    #[DataProvider('lookupNameProvider')]
    public function testTheLookupNameIsTheNameCurlResolves(string $host, string $name): void
    {
        self::assertSame($name, AsciiHostUrl::lookupName($host));
    }

    /** @return iterable<string, array{string, string}> */
    public static function lookupNameProvider(): iterable
    {
        yield 'an ASCII name in capitals' => ['NTFY.sh', 'ntfy.sh'];
        yield 'a trailing dot' => ['ntfy.sh.', 'ntfy.sh'];
        yield 'a percent-encoded dot' => ['discord%2Ecom', 'discord.com'];
        yield 'fullwidth letters' => ["\u{FF44}\u{FF49}scord.com", 'discord.com'];
        yield 'an ideographic full stop' => ["ntfy\u{3002}sh", 'ntfy.sh'];
        yield 'a Unicode name' => ['plëx.local', 'xn--plx-kma.local'];
        yield 'a name ICU refuses keeps its decoded bytes' => ["A%FFb.example", "a\xFFb.example"];
    }
}
