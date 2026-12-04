<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Config\Icon;
use PHPUnit\Framework\TestCase;

final class GeneralSearchTypeCatalogTest extends TestCase
{
    public function testMissingFilterDefaultsToEverySupportedType(): void
    {
        self::assertSame(GeneralSearchTypeCatalog::all(), GeneralSearchTypeCatalog::parse(null));
    }

    public function testExplicitFilterPreservesCatalogOrderAndDropsUnknownTypes(): void
    {
        self::assertSame(
            ['movie', 'person', 'track'],
            GeneralSearchTypeCatalog::parse('person,unknown,track,movie'),
        );
    }

    public function testExplicitEmptyFilterSearchesNoTypes(): void
    {
        self::assertSame([], GeneralSearchTypeCatalog::parse(''));
    }

    public function testStoredValueKeepsCatalogOrderAndDropsUnknownTypes(): void
    {
        self::assertSame(
            'movie,person,track',
            GeneralSearchTypeCatalog::toStoredValue('person,unknown,track,movie'),
        );
    }

    public function testStoredValueOfEmptyMeansEveryTypeOff(): void
    {
        self::assertSame('', GeneralSearchTypeCatalog::toStoredValue(''));
    }

    /**
     * A new install searches the titles and the people, and leaves out episodes, tracks, and
     * files, which add the most results. The default is in stored form, so it reads back as it is.
     */
    public function testRegistryDefaultIsTheTitlesArtistsAndPeopleInStoredForm(): void
    {
        self::assertSame(GeneralSearchTypeCatalog::SETTING_KEY, 'ui.top_search_types');
        $default = SettingsRegistry::defaultFor(GeneralSearchTypeCatalog::SETTING_KEY);
        self::assertSame('movie,series,album,artist,person', $default);
        self::assertSame($default, GeneralSearchTypeCatalog::toStoredValue((string) $default));
    }

    /** The types the top bar lists, in the order a person looks for them. */
    public function testTheTypesAreListedTitlesFirstThenTheirParts(): void
    {
        self::assertSame(['movie', 'series', 'album', 'artist', 'person', 'episode', 'track', 'file'], GeneralSearchTypeCatalog::all());
    }

    public function testPaddedAndRepeatedTypesKeepCatalogOrder(): void
    {
        self::assertSame(['movie', 'person'], GeneralSearchTypeCatalog::parse(' person , ,movie, person ,unknown'));
        self::assertSame('movie,person', GeneralSearchTypeCatalog::toStoredValue(' person ,movie,person'));
    }

    public function testSearchTypesExposeTheirLabelsAndIcons(): void
    {
        $types = [
            'movie' => ['Movie', 'Movies', Icon::MovieType],
            'series' => ['Series', 'Series', Icon::SeriesType],
            'album' => ['Album', 'Albums', Icon::AlbumType],
            'artist' => ['Artist', 'Artists', Icon::ArtistType],
            'person' => ['Person', 'People', Icon::PersonType],
            'episode' => ['Episode', 'Episodes', Icon::EpisodeType],
            'track' => ['Track', 'Tracks', Icon::TrackType],
            'file' => ['File', 'Files', Icon::FileType],
        ];
        $options = [];
        foreach ($types as $type => [$label, $plural, $icon]) {
            self::assertSame($label, GeneralSearchTypeCatalog::label($type));
            self::assertSame($icon->classes(), GeneralSearchTypeCatalog::icon($type));
            $options[] = ['value' => $type, 'label' => $plural, 'icon' => $icon->classes()];
        }
        self::assertSame($options, GeneralSearchTypeCatalog::options());
        self::assertSame('Media', GeneralSearchTypeCatalog::label('unknown'));
        self::assertSame(Icon::UnknownType->classes(), GeneralSearchTypeCatalog::icon('unknown'));
    }

    /** Every kind's title type and entry type is offered, so a new kind cannot be left out. */
    public function testEveryKindIsOffered(): void
    {
        foreach (MediaKind::cases() as $kind) {
            self::assertContains($kind->titleKind(), GeneralSearchTypeCatalog::all());
            self::assertSame($kind, GeneralSearchTypeCatalog::titleKindOf($kind->titleKind()));
            $entryType = $kind->entrySearchType();
            if ($entryType !== null) {
                self::assertContains($entryType, GeneralSearchTypeCatalog::all());
                self::assertSame($kind, GeneralSearchTypeCatalog::entryKindOf($entryType));
            }
        }
        self::assertSame(['movie', 'series', 'album'], GeneralSearchTypeCatalog::titleTypes());
        self::assertSame(['episode', 'track'], GeneralSearchTypeCatalog::entryTypes());
        self::assertNull(GeneralSearchTypeCatalog::titleKindOf('show'));
        self::assertNull(GeneralSearchTypeCatalog::titleKindOf(GeneralSearchTypeCatalog::ARTIST));
        self::assertNull(GeneralSearchTypeCatalog::entryKindOf(GeneralSearchTypeCatalog::PERSON));
        self::assertNull(GeneralSearchTypeCatalog::titleKindOf(GeneralSearchTypeCatalog::FILE));
        self::assertNull(GeneralSearchTypeCatalog::entryKindOf(GeneralSearchTypeCatalog::FILE));
    }
}
