<?php

declare(strict_types=1);

namespace Tests\Unit\Library\MetadataChoices;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoices;
use PHPUnit\Framework\TestCase;

/** What a change makes of a title's choices: only the parts it sets, and only those the kind has. */
final class MetadataChoicePatchTest extends TestCase
{
    public function testOnlyTheSetPartsChangeAndADefaultTakesOneBack(): void
    {
        $had = new MetadataChoices(MetadataSource::from('plex'), 'es-MX', 'MX', true);

        self::assertEquals($had, (new MetadataChoicePatch([]))->applied($had, MediaKind::Movie));
        self::assertEquals(
            new MetadataChoices(null, 'es-MX', 'GB', true),
            (new MetadataChoicePatch([MetadataChoicePart::FirstSource, MetadataChoicePart::CertificationCountry], null, 'fr', 'GB'))->applied($had, MediaKind::Series),
            'What is not set stays.',
        );
        self::assertEquals(
            new MetadataChoices(MetadataSource::from('plex'), 'es-MX', 'MX'),
            (new MetadataChoicePatch([MetadataChoicePart::OriginalTitle]))->applied($had, MediaKind::Series),
        );
        self::assertFalse((new MetadataChoicePatch([MetadataChoicePart::OriginalTitle], useOriginalTitle: false))->applied($had, MediaKind::Movie)->useOriginalTitle);
    }

    public function testAnAlbumTakesAFirstSourceThatHoldsMusicAndNothingElse(): void
    {
        $all = [MetadataChoicePart::FirstSource, MetadataChoicePart::Language, MetadataChoicePart::CertificationCountry, MetadataChoicePart::OriginalTitle];
        $none = new MetadataChoices();

        self::assertEquals(new MetadataChoices(MetadataSource::from('mediainfo')), (new MetadataChoicePatch($all, MetadataSource::from('mediainfo'), 'fr', 'GB', null, true))->applied($none, MediaKind::Music));
        self::assertEquals($none, (new MetadataChoicePatch($all, MetadataSource::from('themoviedb'), 'fr', 'GB'))->applied($none, MediaKind::Music));
        self::assertEquals($none, (new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::from('mediainfo')))->applied($none, MediaKind::Movie));
        self::assertTrue(MetadataChoicePatch::gives(null, null));
        self::assertTrue(MetadataChoicePatch::gives(MetadataSource::from('nfo'), MediaKind::Series));
        self::assertTrue(MetadataChoicePatch::gives(MetadataSource::from('nfo'), MediaKind::Music));
        self::assertFalse(MetadataChoicePatch::gives(MetadataSource::from('nfo'), null));
    }

    public function testAnOrdersProviderGoesFirstUnlessTheFirstSourceIsSet(): void
    {
        $had = new MetadataChoices(MetadataSource::from('plex'), 'es-MX', 'MX', true);
        $tmdb = MetadataSource::from('themoviedb');

        self::assertEquals(new MetadataChoices($tmdb, 'es-MX', 'MX', true), (new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder]))->withOrderOf($had, $tmdb));
        self::assertEquals($had, (new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder, MetadataChoicePart::FirstSource]))->withOrderOf($had, $tmdb));
        self::assertEquals($had, (new MetadataChoicePatch([MetadataChoicePart::EpisodeOrder]))->withOrderOf($had, null));
    }
}
