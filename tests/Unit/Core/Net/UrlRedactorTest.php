<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlRedactorTest extends TestCase
{
    /**
     * The shape of the line that leaked, with a made-up key. ServarrCoverClient retries with
     * the key in the query string, and HttpClient logged the result verbatim.
     */
    public function testTheServarrApiKeyIsRemovedFromTheLoggedUrl(): void
    {
        $leaked = 'http://media-server.example.com:8989/api/v3/MediaCover/14417/banner.jpg?apikey=0123456789abcdef0123456789abcdef';

        $redacted = UrlRedactor::redact($leaked);

        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $redacted);
        self::assertSame(
            'http://media-server.example.com:8989/api/v3/MediaCover/14417/banner.jpg?apikey=[redacted]',
            $redacted,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function secretParamProvider(): array
    {
        return [
            'servarr apikey'      => ['http://h/a?apikey=k', 'http://h/a?apikey=[redacted]'],
            'snake api_key'       => ['http://h/a?api_key=k', 'http://h/a?api_key=[redacted]'],
            'external api token'  => ['http://h/a?token=k', 'http://h/a?token=[redacted]'],
            'plex token'          => ['http://h/a?X-Plex-Token=k', 'http://h/a?X-Plex-Token=[redacted]'],
            'bare key'            => ['http://h/a?key=k', 'http://h/a?key=[redacted]'],
            'oauth access_token'  => ['http://h/a?access_token=k', 'http://h/a?access_token=[redacted]'],
            'password'            => ['http://h/a?password=k', 'http://h/a?password=[redacted]'],
            'key in a path'       => ['http://h:8096/Auth/Keys/0f1e2d3c?a=1', 'http://h:8096/Auth/Keys/[redacted]?a=1'],
            'key in an Emby path' => ['http://h/emby/auth/keys/0f1e2d3c', 'http://h/emby/auth/keys/[redacted]'],
            'signature'           => ['http://h/a?signature=k', 'http://h/a?signature=[redacted]'],
            'case-insensitive'    => ['http://h/a?ApiKey=k', 'http://h/a?ApiKey=[redacted]'],
            'not the first param' => ['http://h/a?page=2&apikey=k', 'http://h/a?page=2&apikey=[redacted]'],
            'not the last param'  => ['http://h/a?apikey=k&page=2', 'http://h/a?apikey=[redacted]&page=2'],
            'two secrets'         => ['http://h/a?apikey=k&token=t', 'http://h/a?apikey=[redacted]&token=[redacted]'],
            'a media server key'  => ['DELETE http://h:8096/jf/Auth/Keys/k', 'DELETE http://h:8096/jf/Auth/Keys/[redacted]'],
            'a key in the path and one in the query' => ['http://h/Auth/Keys/k?api_key=t#f', 'http://h/Auth/Keys/[redacted]?api_key=[redacted]#f'],
            'the page token'      => ['/ui/files/7/hls/0/seg_00001.ts?sid=a&_csrf=k', '/ui/files/7/hls/0/seg_00001.ts?sid=a&_csrf=[redacted]'],
            'a download ticket'   => ['/ui/system/backups/12/download?ticket=1796515243.ab.cd', '/ui/system/backups/12/download?ticket=[redacted]'],
            'a support export ticket' => ['/ui/system/support-exports/support-logs_0.1.0_20261205_101700.log.gz/download?ticket=1796515243.ab.cd', '/ui/system/support-exports/support-logs_0.1.0_20261205_101700.log.gz/download?ticket=[redacted]'],
        ];
    }

    #[DataProvider('secretParamProvider')]
    public function testEverySecretParamNameIsRedacted(string $url, string $expected): void
    {
        self::assertSame($expected, UrlRedactor::redact($url));
    }

    /**
     * A log line's whole value is that it identifies the request. Redaction must
     * take the credential and nothing else. `rating_key` and friends end in `key`
     * but are the identifiers that make the line worth reading.
     *
     * @return array<string, array{string}>
     */
    public static function untouchedUrlProvider(): array
    {
        return [
            'a key being made'  => ['http://h:8096/Auth/Keys?app=Tabularr'],
            'no query'          => ['http://media-server:32400/library/metadata/1669855/banner'],
            'ordinary params'   => ['http://h/a?page=2&sort=filename&dir=asc'],
            'rating_key'        => ['http://h/a?rating_key=1669855'],
            'sort_key'          => ['http://h/a?sort_key=title'],
            'cache_key'         => ['http://h/a?cache_key=abc'],
            'keywords'          => ['http://h/a?keywords=matrix'],
            'valueless flag'    => ['http://h/a?verbose'],
            'empty query'       => ['http://h/a?'],
            'fragment only'     => ['http://h/a#top'],
            'path holds an @'   => ['http://h/mail@example/thing'],
            'the list of keys'  => ['http://h/Auth/Keys?app=Tabularr'],
            'a query that names the path' => ['http://h/a?next=/Auth/Keys/x'],
            'not a url at all'  => ['just some text'],
        ];
    }

    #[DataProvider('untouchedUrlProvider')]
    public function testANonSecretUrlSurvivesByteForByte(string $url): void
    {
        self::assertSame($url, UrlRedactor::redact($url));
    }

    public function testTheFragmentIsPreservedAfterARedactedQuery(): void
    {
        self::assertSame(
            'http://h/a?apikey=[redacted]&page=2#section',
            UrlRedactor::redact('http://h/a?apikey=secret&page=2#section'),
        );
    }

    /**
     * `scheme://user:password@host`. The password goes, the username stays. The
     * username says which account made the call, which is why the line is logged.
     */
    public function testBasicAuthUserInfoLosesOnlyThePassword(): void
    {
        self::assertSame(
            'http://admin:[redacted]@host:8989/api/v3/series',
            UrlRedactor::redact('http://admin:hunter2@host:8989/api/v3/series'),
        );
    }

    public function testAUsernameWithoutAPasswordIsLeftAlone(): void
    {
        self::assertSame(
            'http://admin@host/api',
            UrlRedactor::redact('http://admin@host/api'),
        );
    }

    /**
     * An '@' in the query is not userinfo. Redacting it as such would corrupt the
     * URL. And the authority scan must stop at the first '/', '?' or '#'.
     */
    public function testAnAtSignInTheQueryIsNotTreatedAsUserInfo(): void
    {
        self::assertSame(
            'http://host/search?q=a@b.com',
            UrlRedactor::redact('http://host/search?q=a@b.com'),
        );
    }

    /** Redaction is idempotent: a log line re-processed does not nest placeholders. */
    public function testRedactingTwiceChangesNothingTheSecondTime(): void
    {
        $once = UrlRedactor::redact('http://h/a?apikey=secret');

        self::assertSame($once, UrlRedactor::redact($once));
    }

    public function testAnEncodedParamNameIsStillMatched(): void
    {
        self::assertSame(
            'http://h/a?api%5Fkey=[redacted]',
            UrlRedactor::redact('http://h/a?api%5Fkey=secret'),
        );
    }

    /**
     * A trigger's webhook URL names the trigger in its path, so a sentence about whether an app
     * reached Tabularr names only the scheme, host, and port it called.
     */
    #[DataProvider('originCases')]
    public function testTheOriginKeepsOnlyTheSchemeHostAndPort(string $url, string $expected): void
    {
        self::assertSame($expected, UrlRedactor::origin($url));
    }

    /** @return array<string, array{string, string}> */
    public static function originCases(): array
    {
        return [
            'a trigger path'           => ['http://172.18.0.1:7676/hooks/triggers/c02e6a91/sonarr-scan', 'http://172.18.0.1:7676'],
            'no port'                  => ['https://tabularr.example.com/hooks/triggers/2/x?y=1', 'https://tabularr.example.com'],
            'user information'         => ['http://user:secret@host:8080/a', 'http://host:8080'],
            'an IPv6 host'             => ['http://[fd00::1]:7676/hooks/x', 'http://[fd00::1]:7676'],
            'no host'                  => ['/hooks/triggers/2/x', ''],
            'no scheme reads as http'  => ['//host:7676/a', 'http://host:7676'],
        ];
    }

    /** An app's own words that quote a webhook's whole URL name only its address once rewritten. */
    public function testTheUrlInTextBecomesItsOrigin(): void
    {
        $url = 'http://172.18.0.1:7699/hooks/triggers/c02e6a91/sonarr-scan';

        self::assertSame('Unable to post to http://172.18.0.1:7699: refused', UrlRedactor::originIn('Unable to post to ' . $url . ': refused', $url));
        self::assertSame('No URL here.', UrlRedactor::originIn('No URL here.', $url));
        self::assertSame('Kept /hooks/x', UrlRedactor::originIn('Kept /hooks/x', '/hooks/x'));
    }
}
