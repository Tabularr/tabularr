<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\MediaKind;
use App\Config\Model\MediaKindGrain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaKindTest extends TestCase
{
    /**
     * Every spelling of every kind, in the table order of MEDIA_KINDS.md.
     *
     * @return iterable<string, array{MediaKind, string, string, ?string, MediaKindGrain, string, string, ?string, ?string}>
     */
    public static function spellings(): iterable
    {
        yield 'movie' => [MediaKind::Movie, 'movie', 'movie', null, MediaKindGrain::Title, 'Movie', 'movies', null, null];
        yield 'series' => [MediaKind::Series, 'series', 'series', 'episode', MediaKindGrain::VolumeAndEntry, 'Series', 'series', 'Season', 'Episode'];
        yield 'music' => [MediaKind::Music, 'music', 'album', 'track', MediaKindGrain::VolumeAndEntry, 'Music', 'music', 'Disc', 'Track'];
    }

    #[DataProvider('spellings')]
    public function testEachKindSpellsItselfOncePerVocabulary(
        MediaKind $kind,
        string $pathType,
        string $titleKind,
        ?string $entrySearchType,
        MediaKindGrain $grain,
        string $label,
        string $pluralNoun,
        ?string $groupTerm,
        ?string $memberTerm,
    ): void {
        self::assertSame(
            [$pathType, $titleKind, $entrySearchType, $grain, $label, $pluralNoun, $groupTerm, $memberTerm],
            [
                $kind->value,
                $kind->titleKind(),
                $kind->entrySearchType(),
                $kind->grain(),
                $kind->label(),
                $kind->pluralNoun(),
                $kind->groupTerm(),
                $kind->memberTerm(),
            ],
        );
    }

    /** The panel's tab for a title's entries: Episodes, Tracklist, and none for a movie. */
    public function testEachKindNamesItsMemberListTab(): void
    {
        self::assertSame(
            [null, 'Episodes', 'Tracklist'],
            [MediaKind::Movie->memberListLabel(), MediaKind::Series->memberListLabel(), MediaKind::Music->memberListLabel()],
        );
    }

    public function testEachSpellingReadsBackAsItsKind(): void
    {
        foreach (MediaKind::cases() as $kind) {
            self::assertSame($kind, MediaKind::fromPathType($kind->value));
            self::assertSame($kind, MediaKind::fromTitleKind($kind->titleKind()));
        }
    }

    /** A path type maps to the title kind a scan stamps: music to album, movie and series as they are. */
    public function testAPathTypeMapsToItsTitleKind(): void
    {
        self::assertSame(
            ['movie', 'series', 'album', null, null],
            [
                MediaKind::fromPathType('movie')?->titleKind(),
                MediaKind::fromPathType('series')?->titleKind(),
                MediaKind::fromPathType('music')?->titleKind(),
                MediaKind::fromPathType('unknown')?->titleKind(),
                MediaKind::fromPathType(null)?->titleKind(),
            ],
        );
    }

    /** A path left at `unknown`, a null and a value no kind spells all read as no kind. */
    public function testUnknownNullAndForeignSpellingsReadAsNoKind(): void
    {
        self::assertSame(
            [null, null, null, null, null, null, null, null],
            [
                MediaKind::fromPathType('unknown'),
                MediaKind::fromPathType(null),
                MediaKind::fromPathType('album'),
                MediaKind::fromPathType('Movie'),
                MediaKind::fromTitleKind('unknown'),
                MediaKind::fromTitleKind(null),
                MediaKind::fromTitleKind('music'),
                MediaKind::fromTitleKind('show'),
            ],
        );
    }

    /** No kind is stored as `unknown`, which reads back as null. */
    public function testNoKindIsStoredAsUnknown(): void
    {
        self::assertSame('unknown', MediaKind::UNKNOWN_PATH_TYPE);
        self::assertNull(MediaKind::fromPathType(MediaKind::UNKNOWN_PATH_TYPE));
    }

    /** Plex stacks a film and an episode by the same six words and stacks no song. */
    public function testEachKindNamesTheWordsPlexStacksItsPartsBy(): void
    {
        self::assertSame(['part', 'pt', 'cd', 'dvd', 'disc', 'disk'], MediaKind::Movie->partTokens());
        self::assertSame(['part', 'pt', 'cd', 'dvd', 'disc', 'disk'], MediaKind::Series->partTokens());
        self::assertSame([], MediaKind::Music->partTokens());
    }

    /** A title's own words differ from the kind's only for music, whose titles are albums. */
    public function testATitleOfEachKindHasItsOwnWords(): void
    {
        self::assertSame(
            [
                ['Movie', 'Movies', 'Studio'],
                ['Series', 'Series', 'Network'],
                ['Album', 'Albums', 'Label'],
            ],
            array_map(
                static fn(MediaKind $kind): array => [$kind->titleLabel(), $kind->titlePluralLabel(), $kind->companyTerm()],
                MediaKind::cases(),
            ),
        );
    }

    /** An entry search type reads back as its kind, and a kind without entries has none. */
    public function testAnEntrySearchTypeReadsBackAsItsKind(): void
    {
        self::assertSame(
            [MediaKind::Series, MediaKind::Music, null, null, null, null],
            [
                MediaKind::fromEntrySearchType('episode'),
                MediaKind::fromEntrySearchType('track'),
                MediaKind::fromEntrySearchType('movie'),
                MediaKind::fromEntrySearchType('series'),
                MediaKind::fromEntrySearchType(''),
                MediaKind::fromEntrySearchType(null),
            ],
        );
    }
}
