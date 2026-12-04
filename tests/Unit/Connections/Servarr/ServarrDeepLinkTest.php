<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr;

use App\Connections\Servarr\ServarrDeepLink;
use App\Connections\Servarr\ServarrModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the title routes and the identifiers each Servarr web client accepts. */
final class ServarrDeepLinkTest extends TestCase
{
    public function testTagSettingsUseThePathBelowTheConfiguredWebAddress(): void
    {
        self::assertSame('/settings/tags', (new ServarrDeepLink())->tagSettingsPath());
    }

    public function testItServesEveryTypeItsModuleDeclares(): void
    {
        self::assertSame(
            array_column(ServarrModule::descriptors(), 'type'),
            (new ServarrDeepLink())->types(),
        );
        self::assertContains(ServarrDeepLink::class, ServarrModule::services());
    }

    #[DataProvider('titlePaths')]
    public function testTitlePath(string $type, string $slug, ?string $albumId, string $expected): void
    {
        self::assertSame($expected, (new ServarrDeepLink())->titlePath($type, $slug, $albumId));
    }

    /** @return iterable<string, array{string, string, ?string, string}> */
    public static function titlePaths(): iterable
    {
        yield 'series slug' => ['sonarr', 'the-show', 'ignored', '/series/the-show'];
        yield 'movie slug' => ['radarr', 'the-matrix', 'ignored', '/movie/the-matrix'];
        yield 'series encoding' => ['sonarr', ' show/a?b&é ', null, '/series/%20show%2Fa%3Fb%26%C3%A9%20'];
        yield 'movie encoding' => ['radarr', 'movie/a b', null, '/movie/movie%2Fa%20b'];
        yield 'album id' => ['lidarr', '', '49148585-b05f-3e3e-8391-3955b4d62560', '/album/49148585-b05f-3e3e-8391-3955b4d62560'];
        yield 'trimmed album encoding' => ['lidarr', 'ignored', ' album/a b ', '/album/album%2Fa%20b'];
        yield 'missing series slug' => ['sonarr', '', 'ignored', ''];
        yield 'missing movie slug' => ['radarr', '', 'ignored', ''];
        yield 'missing album id' => ['lidarr', 'artist-slug', null, ''];
        yield 'blank album id' => ['lidarr', 'artist-slug', '  ', ''];
        yield 'unknown type' => ['unknown', 'slug', 'id', ''];
    }
}
