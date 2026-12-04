<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\AddressRedactor;
use App\Core\Net\SecretPath;
use App\Core\Net\UrlRedactor;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The secret part of the provider's address reaches nothing that writes a path or a text. */
final class SecretPathTest extends TestCase
{
    private const string SECRET = 'Zk3-_aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789AB';

    public function testARequestNamesThePathWithoutTheSecretPart(): void
    {
        $request = new Request('GET', '/plex-provider/' . self::SECRET . '/library/metadata/matches');

        self::assertSame('/plex-provider', $request->getPath());
        self::assertSame('/library/metadata/matches', $request->secretPath()?->rest);
        self::assertTrue($request->secretPath()->holds(self::SECRET));
        self::assertStringNotContainsString(self::SECRET, print_r($request->secretPath(), true));
        self::assertFalse($request->hasAcceptedSecretPath(), 'Nothing is accepted until the gate says so.');
    }

    public function testEverySpellingOfThePrefixIsCut(): void
    {
        self::assertSame('/plex-provider', (new Request('GET', '/PLEX-Provider/' . self::SECRET))->getPath());
        self::assertSame('/plex-provider', (new Request('GET', '//plex-provider/' . self::SECRET . '/'))->getPath());
        self::assertSame('/', (new Request('GET', '/plex-provider/' . self::SECRET))->secretPath()?->rest);
    }

    public function testNoOtherPathHasASecretPart(): void
    {
        foreach (['/plex-provider', '/plex-providers/x', '/settings/connections/plex-provider/reveal', '/'] as $path) {
            $request = new Request('GET', $path);
            $request->acceptSecretPath();

            self::assertNull($request->secretPath(), $path);
            self::assertSame($path, $request->getPath());
            self::assertFalse($request->hasAcceptedSecretPath(), 'A path with no secret part is accepted by nothing.');
        }
    }

    public function testOnlyTheWholeSecretHolds(): void
    {
        $path = SecretPath::of('/plex-provider/' . self::SECRET);

        self::assertNotNull($path);
        self::assertFalse($path->holds(substr(self::SECRET, 0, -1)));
        self::assertFalse($path->holds(self::SECRET . 'x'));
        self::assertFalse(SecretPath::of('/plex-provider//library')?->holds(''), 'An empty secret opens nothing.');
        self::assertTrue($path->hasHash(SecretPath::hash(self::SECRET)));
        self::assertFalse($path->hasHash(''));
    }

    /** @return iterable<string, array{string}> */
    public static function texts(): iterable
    {
        $secret = self::SECRET;
        yield 'a URL' => ['GET http://192.0.2.20:7676/plex-provider/' . $secret . '/library/metadata/show-1'];
        yield 'a query value' => ['POST http://192.0.2.9:32400/media/providers/metadata?uri=http%3A%2F%2F192.0.2.20%3A7676%2Fplex-provider%2F' . $secret];
        yield 'a query value encoded twice' => ['returnUrl=%252Fplex-provider%252F' . $secret];
        yield 'a JSON string' => ['{"uri":"http:\/\/192.0.2.20:7676\/plex-provider\/' . $secret . '"}'];
        yield 'a path alone' => ['Refused GET /plex-provider/' . $secret . ' from 192.0.2.4'];
        yield 'a slash too many' => ['http://192.0.2.20:7676/plex-provider//' . $secret];
        yield 'another case' => ['/Plex-Provider/' . $secret];
    }

    #[DataProvider('texts')]
    public function testEveryLineThatIsLoggedLosesIt(string $text): void
    {
        foreach ([AddressRedactor::redactWith($text), UrlRedactor::redactText($text), UrlRedactor::redact($text), SecretPath::redact($text)] as $redacted) {
            self::assertStringNotContainsString(self::SECRET, $redacted);
            self::assertStringContainsString(UrlRedactor::PLACEHOLDER, $redacted);
            self::assertSame($redacted, SecretPath::redact($redacted), 'Redacting twice changes nothing.');
        }
    }
}
