<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\ApiCors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiCorsTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function entries(): iterable
    {
        yield 'https' => ['https://tools.example.com', 'https://tools.example.com'];
        yield 'upper case and a slash' => [' HTTPS://Tools.Example.COM/ ', 'https://tools.example.com'];
        yield 'a port' => ['http://10.20.30.40:8080', 'http://10.20.30.40:8080'];
        yield 'the default https port' => ['https://tools.example.com:443', 'https://tools.example.com'];
        yield 'the default http port' => ['http://localhost:80', 'http://localhost'];
        yield 'IPv6' => ['http://[::1]:3000', 'http://[::1]:3000'];
        yield 'a path' => ['https://tools.example.com/app', null];
        yield 'a query' => ['https://tools.example.com?x=1', null];
        yield 'a wildcard' => ['*', null];
        yield 'a wildcard host' => ['https://*.example.com', null];
        yield 'another scheme' => ['ftp://tools.example.com', null];
        yield 'no scheme' => ['tools.example.com', null];
        yield 'port zero' => ['https://tools.example.com:0', null];
        yield 'a port past the range' => ['https://tools.example.com:70000', null];
        yield 'the opaque origin' => ['null', null];
    }

    #[DataProvider('entries')]
    public function testAnEntryReadsAsTheOriginABrowserSends(string $entry, ?string $origin): void
    {
        self::assertSame($origin, ApiCors::normalize($entry));
    }

    public function testAListKeepsEachOriginOnceAndNamesWhatItCannotRead(): void
    {
        $list = 'https://a.example.com, HTTPS://A.example.com/, , http://b.example.com:81, https://c.example.com/x';

        self::assertSame(['https://a.example.com', 'http://b.example.com:81'], ApiCors::parseList($list));
        self::assertSame(['https://c.example.com/x'], ApiCors::invalidEntries($list));
    }

    public function testAnswersOutsideThePublicApiAreLeftAlone(): void
    {
        $response = ApiCors::apply(
            new Request('GET', '/hooks/triggers/4', [], ['Origin' => 'https://a.example.com']),
            new Response('{}'),
            'https://a.example.com',
        );

        self::assertSame([], array_diff_key($response->getHeaders(), ['Content-Type' => true]));
        self::assertFalse(ApiCors::isPreflight(new Request('OPTIONS', '/hooks/triggers/4', [], ['Access-Control-Request-Method' => 'POST'])));
        self::assertFalse(ApiCors::isPreflight(new Request('OPTIONS', '/api/v1/jobs')));
        self::assertTrue(ApiCors::isPreflight(new Request('OPTIONS', '/api/v1/jobs', [], ['Access-Control-Request-Method' => 'POST'])));
    }
}
