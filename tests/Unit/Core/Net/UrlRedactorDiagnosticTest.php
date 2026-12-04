<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies diagnostic redaction without changing useful request details. */
final class UrlRedactorDiagnosticTest extends TestCase
{
    public function testMultipleEmbeddedUrlsAndLiteralSecretsAreRedacted(): void
    {
        self::assertSame(
            'Failed [https://operator:[redacted]@host/a?apikey=[redacted]&page=2] then "https://host/b?X-Plex-Token=[redacted]" with [redacted].',
            UrlRedactor::redactText('Failed [https://operator:password@host/a?apikey=unknown&page=2] then "https://host/b?X-Plex-Token=other" with bare-key.', 'bare-key'),
        );
    }

    public function testEmptyAndOverlappingSecretsKeepThePlaceholderIntact(): void
    {
        self::assertSame('[redacted] [redacted] detail', UrlRedactor::redactText('long-token token detail', '', 'token', 'long-token'));
        self::assertSame('No credential here', UrlRedactor::redactText('No credential here', ''));
    }

    public function testEncodedLiteralSecretsAreRedacted(): void
    {
        self::assertSame('[redacted] [redacted] [redacted]', UrlRedactor::redactText('key /? key%20%2F%3F key+%2F%3F', 'key /?'));
    }

    public function testRequestUrlCredentialsAreRedactedWhenEchoedWithoutAUrl(): void
    {
        self::assertSame(
            'Password [redacted], key [redacted], page 2',
            UrlRedactor::redactHttpMessage('Password p@ss, key private-key, page 2', 'https://operator:p%40ss@host/a?Api%4Bey=private-key&page=2'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function credentialHeaders(): iterable
    {
        yield 'Servarr' => ['X-Api-Key: private-key', 'private-key'];
        yield 'Plex' => ['x-pLeX-tOkEn: private-key', 'private-key'];
        yield 'Emby' => ['X-Emby-Token: private-key', 'private-key'];
        yield 'Bearer' => ['Authorization: Bearer private-key', 'private-key'];
        yield 'MediaBrowser' => ['Authorization: MediaBrowser Token="private-key"', 'private-key'];
    }

    #[DataProvider('credentialHeaders')]
    public function testHeaderCredentialsAreRedactedWhenEchoedAlone(string $header, string $secret): void
    {
        self::assertSame('Rejected [redacted]', UrlRedactor::redactHttpMessage('Rejected ' . $secret, 'https://host/a', [$header]));
    }

    public function testSafeTextAndHeadersStayUnchanged(): void
    {
        self::assertSame(
            'HTTP 503 at https://host/a?rating_key=12&page=2 after 30 seconds',
            UrlRedactor::redactHttpMessage('HTTP 503 at https://host/a?rating_key=12&page=2 after 30 seconds', 'https://host/a', ['Accept: application/json', 'Malformed header']),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function freeTextCredentials(): iterable
    {
        yield 'Bearer' => ['Authorization: Bearer wo75-bearer', 'Authorization: Bearer [redacted]'];
        yield 'Basic' => ['authorization: Basic d283NTpwcml2YXRl', 'authorization: Basic [redacted]'];
        yield 'API key' => ['X-Api-Key: wo75-key', 'X-Api-Key: [redacted]'];
        yield 'Plex token' => ['x-pLeX-tOkEn: wo75-plex', 'x-pLeX-tOkEn: [redacted]'];
        yield 'Quoted header' => ["curl -H 'Authorization: Bearer wo75-quoted'", "curl -H 'Authorization: Bearer [redacted]'"];
        yield 'JSON header' => ['{"X-Api-Key":"wo75-json"}', '{"X-Api-Key":"[redacted]"}'];
        yield 'JSON log lines' => ['{"detail":"marker\nAuthorization: Bearer wo75-json-bearer\nX-Api-Key: wo75-json-key\nhttps://host/a?token=wo75-json-token\nend"}', '{"detail":"marker\nAuthorization: Bearer [redacted]\nX-Api-Key: [redacted]\nhttps://host/a?token=[redacted]\nend"}'];
        yield 'JSON escaped URL' => ['{"detail":"https:\/\/operator:wo75-json-password@host\/a?token=wo75-json-token\nend"}', '{"detail":"https:\/\/operator:[redacted]@host\/a?token=[redacted]\nend"}'];
        yield 'Relative query' => ['/api?apikey=wo75-query&page=2&token=wo75-token', '/api?apikey=[redacted]&page=2&token=[redacted]'];
        yield 'Bare query' => ['apikey=wo75-bare token=wo75-bare-token', 'apikey=[redacted] token=[redacted]'];
        yield 'URL credentials' => ['https://operator:wo75-password@host/api?token=wo75-url', 'https://operator:[redacted]@host/api?token=[redacted]'];
        yield 'Unrelated names' => ['sort_apikey=2 rating_token=3 Not-Authorization: Bearer public', 'sort_apikey=2 rating_token=3 Not-Authorization: Bearer public'];
        yield 'Plex token in JSON' => ['{"X-Plex-Token":"wo75-plex"}', '{"X-Plex-Token":"[redacted]"}'];
        yield 'Plex token as a pair' => ['x-plex-token=wo75-plex', 'x-plex-token=[redacted]'];
        yield 'Media server token header' => ['X-Emby-Token: wo75-emby', 'X-Emby-Token: [redacted]'];
        yield 'Media server authorization' => ['X-Emby-Authorization: MediaBrowser Client="Tabularr", Token="wo75-emby"', 'X-Emby-Authorization: MediaBrowser Client="Tabularr", Token="[redacted]"'];
        yield 'Keys in JSON' => ['{"apiKey":"wo75-a","api_key": "wo75-b","accessToken":"wo75-c","id":7}', '{"apiKey":"[redacted]","api_key": "[redacted]","accessToken":"[redacted]","id":7}'];
        yield 'A key in XML' => ['<ApiKey>wo75-xml</ApiKey>', '<ApiKey>[redacted]</ApiKey>'];
        yield 'Cookies' => ["Cookie: a=wo75-a; b=wo75-b\nAccept: */*", "Cookie: [redacted]\nAccept: */*"];
        yield 'A Discord webhook' => ['POST https://discord.com/api/webhooks/123/wo75-hook failed', 'POST https://discord.com/api/webhooks/123/[redacted] failed'];
        yield 'An API token of this app' => ['token tbr_0123456789abcdef0123 refused', 'token tbr_[redacted] refused'];
        yield 'A hub key' => ['MERCURE_PUBLISHER_JWT_KEY=wo75-key php', 'MERCURE_PUBLISHER_JWT_KEY=[redacted] php'];
        yield 'A JWT' => ['jwt eyJhbGciOiJIUzI1NiJ9.eyJtZXJjdXJlIjp7fX0.wo75signature end', 'jwt eyJ[redacted] end'];
        yield 'A value with spaces, commas and escapes' => ['{"password":"two words, here","access_token":"abc\/def+ghi\"x","id":7}', '{"password":"[redacted]","access_token":"[redacted]","id":7}'];
        yield 'JSON inside a JSON string' => ['{"detail":"{\"password\":\"wo75 pass\",\"page\":2}"}', '{"detail":"{\"password\":\"[redacted]\",\"page\":2}"}'];
        yield 'A value that is not text stays' => ['{"api_key":false,"token":null,"password":{"x":1},"secret":["a"]}', '{"api_key":false,"token":null,"password":{"x":1},"secret":["a"]}'];
        yield 'Longer key names' => ['{"mercure_publisher_jwt_key": "wo75-a","client_secret":"wo75-b","api-key":"wo75-c"}', '{"mercure_publisher_jwt_key": "[redacted]","client_secret":"[redacted]","api-key":"[redacted]"}'];
        yield 'A token scheme' => ['Authorization: Token wo75-token', 'Authorization: Token [redacted]'];
        yield 'An escaped token attribute' => ['"MediaBrowser Token=\"wo75-emby\""', '"MediaBrowser Token=\"[redacted]\""'];
        yield 'A versioned and escaped Discord webhook' => ['https:\/\/discord.com\/api\/v10\/webhooks\/123\/wo75-hook', 'https:\/\/discord.com\/api\/v10\/webhooks\/123\/[redacted]'];
        yield 'A quoted pair' => ['password="two words" and page=2', 'password="[redacted]" and page=2'];
        yield 'Prose stays' => ['Wrong password: check it. Title - Secret: The Movie.mkv', 'Wrong password: check it. Title - Secret: The Movie.mkv'];
        yield 'A password as a pair' => ['password=wo75-pass', 'password=[redacted]'];
        yield 'Adjacent headers' => ["Authorization:\tBearer wo75-first\r\nX-Api-Key: wo75-second\nHTTP 503", "Authorization:\tBearer [redacted]\r\nX-Api-Key: [redacted]\nHTTP 503"];
    }

    #[DataProvider('freeTextCredentials')]
    public function testCredentialShapesInFreeTextAreRedacted(string $text, string $expected): void
    {
        self::assertSame($expected, UrlRedactor::redactText($text));
        self::assertSame($expected, UrlRedactor::redactText($expected));
    }
}
