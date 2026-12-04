<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Release;

use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Library\Release\ReleaseQualityKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A quality name keys the same way in the domain and in the Servarr adapter. */
final class ReleaseQualityKeyTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'Sonarr remux' => ['  BLURAY-1080p REMUX  ', 'remux-1080p'];
        yield 'Sonarr 4K remux' => ['Bluray-2160p Remux', 'remux-2160p'];
        yield 'Radarr remux' => ['Remux-1080p', 'remux-1080p'];
        yield 'web' => [' WEBDL-720p ', 'webdl-720p'];
        yield 'prefix' => ['Prefix Bluray-1080p Remux', 'prefix bluray-1080p remux'];
        yield 'suffix' => ['Bluray-1080p Remux Suffix', 'bluray-1080p remux suffix'];
        yield 'no p' => ['Bluray-1080 Remux', 'bluray-1080 remux'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('names')]
    public function testANameKeysTheSameInTheDomainAndTheAdapter(string $name, string $key): void
    {
        self::assertSame([$key, $key], [ReleaseQualityKey::forName($name), ServarrQualityChoice::keyForName($name)]);
    }
}
