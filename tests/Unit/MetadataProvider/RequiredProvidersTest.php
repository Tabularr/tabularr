<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Model\MediaKind;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\RequiredProviders;
use PHPUnit\Framework\TestCase;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/** Which provider each kind must be matched on, read from the two settings. */
final class RequiredProvidersTest extends TestCase
{
    public function testEachKindRequiresTheProviderItsSettingNames(): void
    {
        $required = new RequiredProviders('tmdb', 'tvdb');

        self::assertTrue($required->requires(MediaKind::Movie, ExternalIdScheme::Tmdb));
        self::assertFalse($required->requires(MediaKind::Movie, ExternalIdScheme::Tvdb));
        self::assertSame([MediaKind::Series], $required->kindsRequiring(ExternalIdScheme::Tvdb));
        self::assertSame([MediaKind::Movie], $required->kindsRequiring(ExternalIdScheme::Tmdb));
    }

    public function testBothRequiresEveryProvider(): void
    {
        $required = new RequiredProviders('tmdb', 'both');

        self::assertSame([MediaKind::Movie, MediaKind::Series], $required->kindsRequiring(ExternalIdScheme::Tmdb));
        self::assertSame([MediaKind::Series], $required->kindsRequiring(ExternalIdScheme::Tvdb));
    }

    public function testAValueNamingNoProviderReadsAsTheDefault(): void
    {
        $required = new RequiredProviders('imdb', 'thetvdb');

        self::assertSame([MediaKind::Movie], $required->kindsRequiring(ExternalIdScheme::Tmdb), 'IMDb is no provider, so movies keep TMDB.');
        self::assertSame([MediaKind::Series], $required->kindsRequiring(ExternalIdScheme::Tvdb), 'A connection type is not a scheme, so series keep TheTVDB.');
        self::assertFalse($required->requires(MediaKind::Music, ExternalIdScheme::Tmdb));
    }

    /**
     * Each provider type is needed for the kinds its id scheme is required for, which Metadata
     * Matches and Explore Library's Sources section both read, and a type no title service
     * serves is needed for none.
     */
    public function testEachProviderTypeIsNeededForTheKindsOfItsScheme(): void
    {
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;
        $registry = new MetadataProviderTitlesRegistry(['themoviedb' => new FakeMetadataProviderTitles(), 'thetvdb' => $tvdb]);

        self::assertSame(
            ['themoviedb' => [MediaKind::Movie], 'thetvdb' => [MediaKind::Series], 'plex' => []],
            (new RequiredProviders('tmdb', 'tvdb'))->kindsByType($registry, ['themoviedb', 'thetvdb', 'plex']),
        );
        self::assertSame(
            ['themoviedb' => [MediaKind::Movie, MediaKind::Series], 'thetvdb' => [MediaKind::Movie, MediaKind::Series]],
            (new RequiredProviders('both', 'both'))->kindsByType($registry, ['themoviedb', 'thetvdb']),
        );
    }
}
