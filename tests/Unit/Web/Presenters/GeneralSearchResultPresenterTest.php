<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Web\Models\GeneralSearchResult;
use App\Web\Presenters\GeneralSearchResultPresenter;
use PHPUnit\Framework\TestCase;

/**
 * Covers the two lines a general-search hit renders as.
 *
 * The bug this class exists to prevent: an entry hit rendered in the *title*
 * idiom. `One More Time (2026)` over `JUJUTSU KAISEN   S3 E2` reads as a show
 * called "One More Time" released in 2026. The year on that row is the
 * episode's air year, and the thing that actually distinguishes the row from
 * its siblings (the ordinal) was buried in the meta line. So the assertions
 * below are all about *which line each fact lands on*, not about punctuation.
 */
final class GeneralSearchResultPresenterTest extends TestCase
{
    // Entries: the ordinal identifies, everything else is context

    public function testAnEpisodeLeadsWithItsOrdinalAndMovesTheYearDown(): void
    {
        $hit = $this->hit(
            entityType: 'episode',
            title: 'One More Time',
            parentTitle: 'JUJUTSU KAISEN',
            releaseYear: 2026,
            volumeNumber: 3,
            entryNumber: 2,
        );

        self::assertSame('S03E02: One More Time', GeneralSearchResultPresenter::title($hit));
        self::assertSame(['JUJUTSU KAISEN', '2026'], GeneralSearchResultPresenter::meta($hit));
        self::assertStringNotContainsString(
            '2026',
            GeneralSearchResultPresenter::title($hit),
            'An air year in the headline reads as the title\'s own release year.',
        );
    }

    public function testATrackLeadsWithItsNumberAndCreditsArtistAndAlbumBelow(): void
    {
        $hit = $this->hit(
            entityType: 'track',
            title: 'One More Time',
            parentTitle: 'The Nature of the Beast',
            artist: 'April Wine',
            releaseYear: 1981,
            volumeNumber: 1,
            entryNumber: 11,
        );

        self::assertSame('Track 11: One More Time', GeneralSearchResultPresenter::title($hit));
        self::assertSame(
            ['April Wine', 'The Nature of the Beast', '1981'],
            GeneralSearchResultPresenter::meta($hit),
        );
    }

    /**
     * Track 1 of disc 2 and track 1 of disc 1 are different songs, so a
     * multi-disc release has to say which disc. The single-disc majority must
     * not, or "Disc 1" pushes the album title out of a narrow dropdown.
     */
    public function testOnlyAMultiDiscReleaseNamesItsDisc(): void
    {
        $onDisc = fn(int $disc): GeneralSearchResult => $this->hit(
            entityType: 'track',
            title: 'Intro',
            parentTitle: 'Feel Again',
            artist: 'Armin van Buuren',
            releaseYear: 2023,
            volumeNumber: $disc,
            entryNumber: 1,
        );

        self::assertSame(
            ['Armin van Buuren', 'Feel Again', 'Disc 2', '2023'],
            GeneralSearchResultPresenter::meta($onDisc(2)),
        );
        self::assertSame(
            ['Armin van Buuren', 'Feel Again', '2023'],
            GeneralSearchResultPresenter::meta($onDisc(1)),
        );
    }

    /**
     * Season 0 is the specials season, a real ordinal. Padding it away (or
     * treating 0 as "no season") would collapse S00E01 onto E01.
     */
    public function testSeasonZeroIsARealSeason(): void
    {
        $hit = $this->hit(
            entityType: 'episode',
            title: 'Making 1899',
            parentTitle: '1899',
            releaseYear: 2022,
            volumeNumber: 0,
            entryNumber: 1,
        );

        self::assertSame('S00E01: Making 1899', GeneralSearchResultPresenter::title($hit));
    }

    /**
     * An unnamed entry keeps the ordinal as its whole headline. The old SQL fell
     * back to the parent title here, which rendered a season of nameless
     * episodes as the show's name repeated down the dropdown.
     */
    public function testAnUnnamedEntryShowsItsOrdinalRatherThanItsParentsName(): void
    {
        $hit = $this->hit(
            entityType: 'episode',
            title: '',
            parentTitle: 'Berlin',
            releaseYear: 2023,
            volumeNumber: 2,
            entryNumber: 4,
        );

        self::assertSame('S02E04', GeneralSearchResultPresenter::title($hit));
        self::assertStringNotContainsString('Berlin', GeneralSearchResultPresenter::title($hit));
        self::assertSame(['Berlin', '2023'], GeneralSearchResultPresenter::meta($hit));
    }

    /** A missing year must not leave the separator dangling. */
    public function testAMissingYearLeavesNoOrphanSeparator(): void
    {
        $hit = $this->hit(
            entityType: 'episode',
            title: 'Pilot',
            parentTitle: 'Elle',
            releaseYear: null,
            volumeNumber: 1,
            entryNumber: 1,
        );

        self::assertSame(['Elle'], GeneralSearchResultPresenter::meta($hit));
    }

    // Titles: the year *is* part of the identity, so it stays up top

    public function testATitleKeepsItsReleaseYearInTheHeadline(): void
    {
        $hit = $this->hit(entityType: 'movie', title: 'The Dark Knight', releaseYear: 2008);

        self::assertSame('The Dark Knight (2008)', GeneralSearchResultPresenter::title($hit));
        self::assertSame(['Movie'], GeneralSearchResultPresenter::meta($hit));
    }

    public function testATitleThatAlreadyCarriesItsYearDoesNotGainASecondOne(): void
    {
        $hit = $this->hit(entityType: 'series', title: 'One More Time (2016)', releaseYear: 2016);

        self::assertSame('One More Time (2016)', GeneralSearchResultPresenter::title($hit));
    }

    public function testAnAlbumCreditsItsArtistOnTheMetaLine(): void
    {
        $hit = $this->hit(
            entityType: 'album',
            title: 'Discovery',
            artist: 'Daft Punk',
            releaseYear: 2001,
        );

        self::assertSame('Discovery (2001)', GeneralSearchResultPresenter::title($hit));
        self::assertSame(['Daft Punk'], GeneralSearchResultPresenter::meta($hit));
    }

    /** Artists and people have no context to show, so the type word fills the line. */
    public function testATypeWithoutContextFallsBackToItsLabel(): void
    {
        foreach (['artist' => 'Artist', 'person' => 'Person'] as $type => $label) {
            $hit = $this->hit(entityType: $type, title: 'Daft Punk');

            self::assertSame('Daft Punk', GeneralSearchResultPresenter::title($hit));
            self::assertSame([$label], GeneralSearchResultPresenter::meta($hit));
        }
    }

    public function testAFileLeadsWithItsNameAndNamesItsTitleBelow(): void
    {
        $file = fn(?MediaKind $kind, string $title, string $artist = '', ?int $year = null): GeneralSearchResult => $this->hit(
            entityType: 'file',
            title: 'Some.File.2160p.mkv',
            parentTitle: $title,
            artist: $artist,
            releaseYear: $year,
            titleKind: $kind,
        );

        self::assertSame('Some.File.2160p.mkv', GeneralSearchResultPresenter::title($file(MediaKind::Movie, 'Heat', '', 1995)));
        self::assertSame(['Heat (1995)'], GeneralSearchResultPresenter::meta($file(MediaKind::Movie, 'Heat', '', 1995)));
        self::assertSame(['The Wire (2002)'], GeneralSearchResultPresenter::meta($file(MediaKind::Series, 'The Wire', '', 2002)));
        self::assertSame(['Daft Punk', 'Discovery', '2001'], GeneralSearchResultPresenter::meta($file(MediaKind::Music, 'Discovery', 'Daft Punk', 2001)));
        self::assertSame(['Untyped'], GeneralSearchResultPresenter::meta($file(null, 'Untyped')));
        self::assertSame(['File'], GeneralSearchResultPresenter::meta($file(null, '', '', 1999)), 'A file with no title names its type.');
    }

    /**
     * Two copies of one series, such as a Spanish dub beside the original, read the same in the
     * list, with one name, one year, and one set of IDs, so a person takes them for one folder.
     */
    public function testRowsThatReadTheSameNameTheirLibraryOrElseTheirFolder(): void
    {
        $copy = fn(string $path, string $library, string $type = 'series'): GeneralSearchResult => $this->hit(
            entityType: $type,
            title: 'The Office (US)',
            releaseYear: 2005,
            titlePath: $path,
            libraryName: $library,
            tvdbId: '73244',
        );

        self::assertSame(
            [
                0 => ['label' => 'Library', 'value' => 'Shows', 'path' => false],
                1 => ['label' => 'Library', 'value' => 'FOREIGN', 'path' => false],
            ],
            GeneralSearchResultPresenter::places([
                $copy('/media/Shows/The Office (US) (2005) {tvdb-73244}', 'Shows'),
                $copy('/media/FOREIGN/The Office (US) (2005) (Spanish) {tvdb-73244}', 'FOREIGN'),
                $this->hit(entityType: 'series', title: 'The Office', releaseYear: 2001, libraryName: 'Shows'),
            ]),
            'Copies in two libraries name their library, and a row no other row reads like names nothing.',
        );
        self::assertSame(
            [
                1 => ['label' => 'Folder', 'value' => 'The Office (US) (2005) (Spanish) {tvdb-73244}', 'path' => false],
                2 => ['label' => 'Folder', 'value' => 'The Office (US) (2005) {tvdb-73244}', 'path' => false],
            ],
            GeneralSearchResultPresenter::places([
                $copy('/media/FOREIGN/The Office (US) (2005) {tvdb-73244}', 'FOREIGN', 'movie'),
                $copy('/media/FOREIGN/The Office (US) (2005) (Spanish) {tvdb-73244}', 'FOREIGN'),
                $copy('/media/FOREIGN/The Office (US) (2005) {tvdb-73244}', 'FOREIGN'),
            ]),
            'Copies in one library name their folder, and a movie does not read the same as a series of its name.',
        );
        self::assertSame(
            [
                0 => ['label' => 'Folder', 'value' => '/tv/a/The Office (US)', 'path' => true],
                1 => ['label' => 'Folder', 'value' => '/tv/b/The Office (US)', 'path' => true],
            ],
            GeneralSearchResultPresenter::places([
                $copy('/tv/a/The Office (US)', 'TV'),
                $copy('/tv/b/The Office (US)', 'TV'),
            ]),
            'Copies whose folders share a name in one library name the folder\'s path.',
        );
    }

    /**
     * A copy that Sonarr does not list carries only the ID in its folder name, while the copy Sonarr
     * lists carries every ID, and a copy named by its folder may differ in letter case, so the rows
     * of one name still read the same where a person chooses between them, and each names its place.
     * Punctuation is part of the name, so "Up" and "Up!" are two names.
     */
    public function testRowsOfOneNameNameTheirPlaceWhateverTheirIdsOrLetterCase(): void
    {
        $copy = fn(string $title, string $path, string $library, ?string $tvdbId, ?string $tmdbId = null): GeneralSearchResult => $this->hit(
            entityType: 'series',
            title: $title,
            releaseYear: 2008,
            titlePath: $path,
            libraryName: $library,
            tvdbId: $tvdbId,
            tmdbId: $tmdbId,
        );

        self::assertSame(
            [
                0 => ['label' => 'Folder', 'value' => '/tv/TV-SHOW/Sanctuary (2008) {tvdb-80159}', 'path' => true],
                1 => ['label' => 'Folder', 'value' => '/tv/FOREIGN/Sanctuary (2008) {tvdb-80159}', 'path' => true],
                2 => ['label' => 'Folder', 'value' => '/tv/FOREIGN/SANCTUARY (2008)', 'path' => true],
            ],
            GeneralSearchResultPresenter::places([
                $copy('Sanctuary', '/tv/TV-SHOW/Sanctuary (2008) {tvdb-80159}', 'TV Shows', '80159', '1310'),
                $copy('Sanctuary', '/tv/FOREIGN/Sanctuary (2008) {tvdb-80159}', 'Foreign', '80159'),
                $copy('SANCTUARY', '/tv/FOREIGN/SANCTUARY (2008)', 'Foreign', null),
                $copy('Sanctuary (Dub)', '/tv/FOREIGN/Sanctuary (2008) (Dub) {tvdb-80159}', 'Foreign', '80159'),
            ]),
        );
        self::assertSame([], GeneralSearchResultPresenter::places([
            $copy('Up', '/tv/a/Up (2008)', 'A', null),
            $copy('Up!', '/tv/b/Up! (2008)', 'B', null),
        ]));
    }

    public function testFilesThatReadTheSameNameWhereEachLies(): void
    {
        $file = fn(string $path, string $titlePath, string $library): GeneralSearchResult => $this->hit(
            entityType: 'file',
            title: 'Pilot.mkv',
            parentTitle: 'The Office (US)',
            releaseYear: 2005,
            titleKind: MediaKind::Series,
            titlePath: $titlePath,
            libraryName: $library,
            libraryFilePath: $path,
        );

        self::assertSame(
            [
                0 => ['label' => 'Folder', 'value' => '/tv/Show/Season 01', 'path' => true],
                1 => ['label' => 'Folder', 'value' => '/tv/Show/Extras', 'path' => true],
            ],
            GeneralSearchResultPresenter::places([
                $file('/tv/Show/Season 01/Pilot.mkv', '/tv/Show', 'TV'),
                $file('/tv/Show/Extras/Pilot.mkv', '/tv/Show', 'TV'),
            ]),
        );
        self::assertSame([], GeneralSearchResultPresenter::places([
            $this->hit(entityType: 'person', title: 'Steve Carell'),
            $this->hit(entityType: 'person', title: 'Steve Carell'),
        ]), 'A person or an artist spans many folders, so it has no place to name.');
    }

    private function hit(
        string $entityType,
        string $title,
        string $parentTitle = '',
        string $artist = '',
        ?int $releaseYear = null,
        ?int $volumeNumber = null,
        ?int $entryNumber = null,
        ?MediaKind $titleKind = null,
        string $titlePath = '/library/example',
        string $libraryName = '',
        ?string $tvdbId = null,
        string $libraryFilePath = '',
        ?string $tmdbId = null,
    ): GeneralSearchResult {
        return new GeneralSearchResult(
            entityType: $entityType,
            entityId: 1,
            mediaTitleId: 1,
            title: $title,
            parentTitle: $parentTitle,
            artist: $artist,
            titlePath: $titlePath,
            releaseYear: $releaseYear,
            tvdbId: $tvdbId,
            tmdbId: $tmdbId,
            imdbId: null,
            volumeNumber: $volumeNumber,
            entryNumber: $entryNumber,
            libraryFilePath: $libraryFilePath,
            titleKind: $titleKind,
            libraryName: $libraryName,
        );
    }
}
