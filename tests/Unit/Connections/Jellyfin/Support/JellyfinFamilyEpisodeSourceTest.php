<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Support;

use App\Connections\Jellyfin\Support\JellyfinFamilyEpisodeSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The provider a Jellyfin or Emby library reads its episodes from, by the server's own answers (Jellyfin 10.11.11 and Emby 4.9.5, lab, 2026-12-23). */
final class JellyfinFamilyEpisodeSourceTest extends TestCase
{
    private const array JELLYFIN = ['TheMovieDb' => true, 'The Open Movie Database' => true];
    private const array EMBY = ['TheTVDB' => false, 'TheMovieDb' => false, 'The Open Movie Database' => false];

    /**
     * @param array<string, bool> $installed
     * @param array<array-key, mixed> $library
     */
    #[DataProvider('libraries')]
    public function testTheFirstInstalledSourceTheLibraryUsesIsTheOne(array $library, array $installed, ?ExternalIdScheme $provider): void
    {
        self::assertSame($provider, JellyfinFamilyEpisodeSource::of($library, $installed));
    }

    /** @return iterable<string, array{array<array-key, mixed>, array<string, bool>, ExternalIdScheme|null}> */
    public static function libraries(): iterable
    {
        $chosen = static fn(array $uses, ?array $order = null): array => ['LibraryOptions' => ['TypeOptions' => [['Type' => 'Series', 'MetadataFetchers' => ['TheTVDB']], ['Type' => 'Episode', 'MetadataFetchers' => $uses, 'MetadataFetcherOrder' => $order ?? $uses]]]];
        yield 'Jellyfin as it is installed' => [['LibraryOptions' => ['TypeOptions' => []]], self::JELLYFIN, ExternalIdScheme::Tmdb];
        yield 'Emby with TheTVDB put first' => [$chosen(['TheTVDB', 'TheMovieDb']), self::EMBY, ExternalIdScheme::Tvdb];
        yield 'an Emby library that chooses no source' => [['LibraryOptions' => ['TypeOptions' => []]], self::EMBY, null];
        yield 'a source the library names and the server lacks' => [$chosen(['TheTVDB', 'TheMovieDb']), self::JELLYFIN, ExternalIdScheme::Tmdb];
        yield 'Jellyfin with the TheTVDB plugin first' => [$chosen(['TheMovieDb', 'TheTVDB'], ['TheTVDB', 'TheMovieDb']), ['TheTVDB' => true, ...self::JELLYFIN], ExternalIdScheme::Tvdb];
        yield 'Emby with TMDB put first' => [$chosen(['TheMovieDb', 'TheTVDB']), self::EMBY, ExternalIdScheme::Tmdb];
        yield 'a source in the order that is turned off' => [$chosen(['TheMovieDb'], ['TheTVDB', 'TheMovieDb']), self::EMBY, ExternalIdScheme::Tmdb];
        yield 'a library that reads neither' => [$chosen(['The Open Movie Database']), self::JELLYFIN, null];
        yield 'every source turned off' => [$chosen([]), self::JELLYFIN, null];
        yield 'a library with no options' => [[], self::JELLYFIN, ExternalIdScheme::Tmdb];
    }
}
