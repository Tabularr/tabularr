<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\MetadataProvider\MetadataProviderWitnesses;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use PHPUnit\Framework\TestCase;

/** Which fetched records are refused as another work. */
final class MetadataProviderWitnessesTest extends TestCase
{
    private const array LINKS = ['tmdb' => '297859', 'imdb' => 'tt3200002'];

    public function testAConvertedTheTvdbMovieRecordAYearOffTheManagersCarriesItsName(): void
    {
        $sources = self::movie('Drone', 2014);
        $converted = new MetadataProviderAnchor('159179', MetadataProviderMatchKind::ConvertedId, MetadataSource::SERVARR, ExternalIdScheme::Tmdb);

        self::assertFalse(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, self::LINKS, 'Drone', 'Drone', 2015));
        self::assertFalse(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, self::LINKS, 'Drone', 'Drone', 2013));
        self::assertTrue(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, self::LINKS, 'Drone', 'Drone', 2016), 'Two years off is another year.');
        self::assertTrue(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, self::LINKS, 'Ghost', 'Ghost', 2014), 'The name still has to agree.');
    }

    public function testARecordOnAMediaServersIdNeedsTheManagersExactYear(): void
    {
        $sources = self::movie('Drone', 2014);
        $server = new MetadataProviderAnchor('159179', MetadataProviderMatchKind::SourceId, 'plex', ExternalIdScheme::Tvdb);

        self::assertTrue(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $server, ['tmdb' => '1'], 'Drone', 'Drone', 2015));
        self::assertFalse(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $server, ['tmdb' => '1'], 'Drone', 'Drone', 2014));
    }

    public function testAConvertedTmdbRecordNeedsTheManagersExactYear(): void
    {
        $sources = new MetadataProviderTitleSources(1, MediaKind::Series, '/tv/Drone', [MetadataSource::SERVARR => ['tvdb' => '500', 'imdb' => 'tt1']], 'Drone', 2014, '1:1');
        $converted = new MetadataProviderAnchor('900', MetadataProviderMatchKind::ConvertedId, MetadataSource::SERVARR, ExternalIdScheme::Tvdb);

        self::assertTrue(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tmdb, $converted, ['tvdb' => '500', 'imdb' => 'tt2'], 'Drone', 'Drone', 2015));
    }

    public function testAnIdCutByItsLastDigitIsAnotherId(): void
    {
        $witnesses = ['tmdb' => '964978', 'imdb' => 'tt15427340'];

        self::assertTrue(MetadataProviderWitnesses::disputes(['tmdb' => '964978', 'imdb' => 'tt1542734'], $witnesses));
        self::assertTrue(MetadataProviderWitnesses::disputes(['tmdb' => '96497'], $witnesses));
        self::assertFalse(MetadataProviderWitnesses::disputes(['tmdb' => '964978', 'imdb' => 'TT15427340'], $witnesses));
        self::assertSame(MetadataProviderIdVerdict::Contradicted, MetadataProviderWitnesses::verdict(['imdb' => 'tt1542734'], $witnesses));
    }

    public function testAConvertedRecordWithACutImdbIdStaysOnlyByTheManagersNameAndYear(): void
    {
        $sources = new MetadataProviderTitleSources(1, MediaKind::Movie, '/movies/Good Girl Jane', [MetadataSource::SERVARR => ['tmdb' => '964978', 'imdb' => 'tt15427340']], 'Good Girl Jane', 2024, '2:1');
        $converted = new MetadataProviderAnchor('371310', MetadataProviderMatchKind::ConvertedId, MetadataSource::SERVARR, ExternalIdScheme::Tmdb);
        $links = ['tmdb' => '964978', 'imdb' => 'tt1542734'];

        self::assertTrue(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, $links, 'Good Girl Jane', 'Good Girl Jane', 2022));
        self::assertFalse(MetadataProviderWitnesses::refuses($sources, ExternalIdScheme::Tvdb, $converted, $links, 'Good Girl Jane', 'Good Girl Jane', 2024));
    }

    private static function movie(string $title, int $year): MetadataProviderTitleSources
    {
        return new MetadataProviderTitleSources(1, MediaKind::Movie, '/movies/' . $title, [MetadataSource::SERVARR => ['tmdb' => '297859', 'imdb' => 'tt3100001']], $title, $year, '2:1');
    }
}
