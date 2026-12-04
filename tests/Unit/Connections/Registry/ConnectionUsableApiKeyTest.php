<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbCredential;
use App\Connections\Tvdb\TvdbCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A connection's own key, as a provider row records it, is the one the provider's credential sends
 * in place of the key the build carries.
 */
final class ConnectionUsableApiKeyTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function keys(): iterable
    {
        yield 'no key' => ['', false];
        yield 'blanks' => ['  ', false];
        yield 'the template prompt' => [Connection::PLACEHOLDER_API_KEY, false];
        yield 'a key' => ['0123456789abcdef0123456789abcdef', true];
    }

    #[DataProvider('keys')]
    public function testAConnectionsOwnKeyIsTheOneItsCredentialSends(string $key, bool $own): void
    {
        $connection = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', $key, '');

        self::assertSame($own, $connection->hasUsableApiKey());
        self::assertSame($own, !TmdbCredential::forConnectionKey($key)->isProjectKey);
        self::assertSame($own, !TvdbCredential::forConnectionKey($key)->isProjectKey);
    }
}
