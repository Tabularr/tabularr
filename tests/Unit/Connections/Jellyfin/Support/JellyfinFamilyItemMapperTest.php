<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Support;

use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;

/**
 * The mapper owns ALL normalization, because `mediaserver_*` is one table filled by
 * three services and its worst failure mode is the same column carrying two different
 * units: green in every test that only checks "a value arrived", garbage in the UI.
 *
 * Payload fragments here are copied from live captures against Jellyfin 10.11.11 and
 * Emby 4.9.5.0, not invented.
 */
final class JellyfinFamilyItemMapperTest extends TestCase
{
    // Unit conversions

    /**
     * The one conversion that would be invisible without a test: Jellyfin's `CriticRating` is 0–100
     * while the column is 0–10. A live probe confirmed the scale with a matched pair on one item.
     * `CriticRating: 100` beside `CommunityRating: 6.933`.
     */
    /**
     * An item's `People`, as Jellyfin 10.11.11 sent them for a series on guest 1075: each person in
     * a role Tabularr keeps, in the server's billing order, with the character of an actor and the
     * tag of the person's photo. A type Tabularr keeps no role for is left out, and an actor listed
     * twice keeps the first billing and both characters.
     */
    public function testPeopleKeepTheRolesTabularrStoresInBillingOrder(): void
    {
        $credits = JellyfinFamilyItemMapper::people(['People' => [
            ['Name' => 'Ramy Youssef', 'Id' => '6a20af20b896217ac5ca40381083df6b', 'Role' => 'Rumi Hussein (voice)', 'Type' => 'Actor', 'PrimaryImageTag' => '57d6fb2e833c1d173362c9280ac35948'],
            ['Name' => 'Pat Smith', 'Id' => '11', 'Role' => '', 'Type' => 'Director'],
            ['Name' => 'Lee Kay', 'Id' => '12', 'Role' => 'Music', 'Type' => 'Composer'],
            ['Name' => 'Ramy Youssef', 'Id' => '6a20af20b896217ac5ca40381083df6b', 'Role' => 'Hussein Hussein (voice)', 'Type' => 'Actor'],
            ['Name' => '  ', 'Id' => '13', 'Type' => 'Actor'],
            ['Name' => 'Kim Lane', 'Id' => '14', 'Role' => 'Ana', 'Type' => 'Actor'],
            ['Name' => 'Ari Bloom', 'Id' => '15', 'Type' => 'Writer'],
            ['Name' => 'Jo Ames', 'Id' => '16', 'Type' => 'Producer'],
        ]]);

        self::assertSame([
            ['name' => 'Ramy Youssef', 'id' => '6a20af20b896217ac5ca40381083df6b', 'role_kind' => 'actor', 'character' => 'Rumi Hussein (voice) / Hussein Hussein (voice)', 'image_tag' => '57d6fb2e833c1d173362c9280ac35948'],
            ['name' => 'Kim Lane', 'id' => '14', 'role_kind' => 'actor', 'character' => 'Ana', 'image_tag' => null],
            ['name' => 'Pat Smith', 'id' => '11', 'role_kind' => 'director', 'character' => null, 'image_tag' => null],
            ['name' => 'Ari Bloom', 'id' => '15', 'role_kind' => 'writer', 'character' => null, 'image_tag' => null],
            ['name' => 'Jo Ames', 'id' => '16', 'role_kind' => 'producer', 'character' => null, 'image_tag' => null],
        ], $credits);
        self::assertSame([], JellyfinFamilyItemMapper::people(['Name' => 'No People field']));
    }

    /** A title keeps the first fifty billed actors, as it does from Plex. */
    public function testPeopleKeepTheFirstFiftyActors(): void
    {
        $people = [];
        for ($i = 0; $i < 60; $i++) {
            $people[] = ['Name' => 'Actor ' . $i, 'Id' => (string) $i, 'Type' => 'Actor'];
        }
        $people[] = ['Name' => 'The Director', 'Id' => 'd', 'Type' => 'Director'];

        $credits = JellyfinFamilyItemMapper::people(['People' => $people]);

        self::assertCount(51, $credits);
        self::assertSame('Actor 49', $credits[49]['name']);
        self::assertSame('director', $credits[50]['role_kind']);
    }

    public function testCriticRatingIsDividedByTenOntoTheCanonicalZeroToTenScale(): void
    {
        self::assertSame(10.0, JellyfinFamilyItemMapper::criticRating(100));
        self::assertSame(7.4, JellyfinFamilyItemMapper::criticRating(74));
        self::assertSame(0.0, JellyfinFamilyItemMapper::criticRating(0), 'a real 0 rating is a value, not "empty"');
        self::assertNull(JellyfinFamilyItemMapper::criticRating(null));
        self::assertNull(JellyfinFamilyItemMapper::criticRating(''));
    }

    /**
     * Jellyfin emits SEVEN fractional digits, more than microsecond precision, so this
     * pins the real format rather than a tidied-up one.
     */
    public function testDateTimeConvertsSevenDigitFractionalIsoToCanonicalNaiveUtc(): void
    {
        self::assertSame('2026-08-04 13:20:04', JellyfinFamilyItemMapper::dateTime('2026-08-04T13:20:04.2815696Z'));
        self::assertSame('1981-03-01 08:00:00', JellyfinFamilyItemMapper::dateTime('1981-03-01T08:00:00.0000000Z'));
        self::assertSame('2026-08-04 13:20:04', JellyfinFamilyItemMapper::dateTime('2026-08-04T13:20:04Z'));
    }

    public function testDateTimeReturnsNullForAbsentOrUnparseableValues(): void
    {
        self::assertNull(JellyfinFamilyItemMapper::dateTime(null));
        self::assertNull(JellyfinFamilyItemMapper::dateTime(''));
        self::assertNull(JellyfinFamilyItemMapper::dateTime('   '));
        self::assertNull(JellyfinFamilyItemMapper::dateTime('not a date'));
    }

    /**
     * Jellyfin sends `0001-01-01T07:53:00.0000000Z` as the `PremiereDate` of an album track
     * with no date. A year below 1000 is that placeholder, so every grain stores no date.
     */
    public function testAPremiereDateOrProductionYearBelowOneThousandIsNoDate(): void
    {
        $placeholder = ['Id' => '45', 'PremiereDate' => '0001-01-01T07:53:00.0000000Z', 'ProductionYear' => 1];

        $rows = [
            'track'   => JellyfinFamilyItemMapper::trackData($placeholder, 'music'),
            'episode' => JellyfinFamilyItemMapper::episodeData($placeholder, 'shows'),
            'album'   => JellyfinFamilyItemMapper::albumTitleData($placeholder, 'music'),
            'movie'   => JellyfinFamilyItemMapper::videoTitleData($placeholder + ['Type' => 'Movie'], 'movies'),
        ];
        foreach ($rows as $grain => $row) {
            self::assertArrayHasKey('originally_available_at', $row, $grain);
            self::assertNull($row['originally_available_at'] ?? null, $grain);
        }
        foreach (['album', 'movie'] as $grain) {
            self::assertArrayHasKey('year', $rows[$grain], $grain);
            self::assertNull($rows[$grain]['year'] ?? null, $grain);
        }

        self::assertNull(JellyfinFamilyItemMapper::releaseDate('0999-12-31T00:00:00Z'));
        self::assertNull(JellyfinFamilyItemMapper::releaseYear(0));
        self::assertSame('1000-01-01 00:00:00', JellyfinFamilyItemMapper::releaseDate('1000-01-01T00:00:00Z'));
        self::assertSame(1000, JellyfinFamilyItemMapper::releaseYear('1000'));
        $dated = JellyfinFamilyItemMapper::trackData(['Id' => '46', 'PremiereDate' => '1974-10-06T00:00:00.0000000Z'], 'music');
        self::assertSame('1974-10-06 00:00:00', $dated['originally_available_at'] ?? null);
    }

    // Provider ids

    /** An episode keeps the ids its server sends, whichever way the server spells the key. A song has none. */
    public function testAnEpisodeKeepsItsProviderIds(): void
    {
        $jellyfin = JellyfinFamilyItemMapper::episodeData(['Id' => 'a', 'ProviderIds' => ['Tvdb' => '202', 'Imdb' => 'tt303']], 'shows');
        $emby = JellyfinFamilyItemMapper::episodeData(['Id' => 'b', 'ProviderIds' => ['Tvdb' => '202', 'IMDB' => 'tt303', 'Tmdb' => '101']], 'shows');
        $unmatched = JellyfinFamilyItemMapper::episodeData(['Id' => 'c', 'ProviderIds' => []], 'shows');

        self::assertSame([null, 202, 'tt303'], [$jellyfin['tmdb_id'] ?? null, $jellyfin['tvdb_id'] ?? null, $jellyfin['imdb_id'] ?? null]);
        self::assertSame([101, 202, 'tt303'], [$emby['tmdb_id'] ?? null, $emby['tvdb_id'] ?? null, $emby['imdb_id'] ?? null]);
        self::assertSame([null, null, null], [$unmatched['tmdb_id'] ?? null, $unmatched['tvdb_id'] ?? null, $unmatched['imdb_id'] ?? null]);
        self::assertArrayNotHasKey('tmdb_id', JellyfinFamilyItemMapper::trackData(['Id' => 'd', 'ProviderIds' => ['Tmdb' => '1']], 'music'));
    }

    /**
     * The keys are capitalized and the VALUES ARE STRINGS on both servers. A lowercase
     * lookup, or storing `"30709"` where an int is expected, both fail silently.
     */
    public function testExternalIdsReadCapitalizedKeysAndCastStringValues(): void
    {
        $ids = JellyfinFamilyItemMapper::externalIds([
            'ProviderIds' => ['Imdb' => 'tt0081964', 'Tmdb' => '30709', 'Tvdb' => '407575'],
        ]);

        self::assertSame(30709, $ids['tmdb_id']);
        self::assertSame(407575, $ids['tvdb_id']);
        self::assertSame('tt0081964', $ids['imdb_id'], 'imdb ids stay strings — tt-prefixed');
    }

    /**
     * Jellyfin and Emby read the NFO files a Sonarr that serves another source's data writes, with
     * the stand-ins it keeps in the TheTVDB id field: 1,000,000,000 plus the TMDB id for a series and
     * ids from 180,000,000 upward for its episodes. Neither is a TheTVDB id.
     */
    public function testExternalIdsLeaveOutATvdbIdTheTvdbNeverIssued(): void
    {
        foreach (['1000012345', '180000001', '100000000'] as $standIn) {
            $ids = JellyfinFamilyItemMapper::externalIds(['ProviderIds' => ['Tmdb' => '12345', 'Tvdb' => $standIn]]);
            self::assertNull($ids['tvdb_id'], $standIn);
            self::assertSame(12345, $ids['tmdb_id']);
        }
        self::assertSame(99999999, JellyfinFamilyItemMapper::externalIds(['ProviderIds' => ['Tvdb' => '99999999']])['tvdb_id']);
    }

    public function testExternalIdsAreNullWhenProviderIdsIsAbsentOrEmpty(): void
    {
        foreach ([[], ['ProviderIds' => []], ['ProviderIds' => 'nonsense']] as $item) {
            $ids = JellyfinFamilyItemMapper::externalIds($item);
            self::assertNull($ids['tmdb_id']);
            self::assertNull($ids['tvdb_id']);
            self::assertNull($ids['imdb_id']);
            self::assertNull($ids['tvmaze_id']);
        }
    }

    /** Emby keys a series' ids `IMDB` and `TV Maze`, where Jellyfin writes `Imdb` and `TvMaze`. */
    public function testExternalIdsReadEitherServersSpellingOfAProviderKey(): void
    {
        $emby = JellyfinFamilyItemMapper::externalIds([
            'ProviderIds' => ['IMDB' => 'tt2879552', 'TV Maze' => '5529', 'Tvdb' => '301824'],
        ]);
        $jellyfin = JellyfinFamilyItemMapper::externalIds([
            'ProviderIds' => ['Imdb' => 'tt2879552', 'TvMaze' => '5529'],
        ]);

        self::assertSame('tt2879552', $emby['imdb_id']);
        self::assertSame(5529, $emby['tvmaze_id']);
        self::assertSame(301824, $emby['tvdb_id']);
        self::assertSame('tt2879552', $jellyfin['imdb_id']);
        self::assertSame(5529, $jellyfin['tvmaze_id']);
    }

    /** MusicBrainz ids are GUIDs. Casting them to int would collapse every one to 0. */
    public function testProviderIdReturnsMusicBrainzGuidsAsOpaqueStrings(): void
    {
        $item = ['ProviderIds' => [
            'MusicBrainzAlbum'  => '8759e986-ce9d-4e8e-9658-06685dee18db',
            'MusicBrainzArtist' => 'c0437b64-4063-4f76-8082-1a865753b8e9',
        ]];

        self::assertSame('8759e986-ce9d-4e8e-9658-06685dee18db', JellyfinFamilyItemMapper::providerId($item, 'MusicBrainzAlbum'));
        self::assertNull(JellyfinFamilyItemMapper::providerId($item, 'MusicBrainzTrack'));
        self::assertNull(JellyfinFamilyItemMapper::providerId([], 'MusicBrainzAlbum'));
    }

    // Remote ids, all TEXT

    /** Jellyfin 32-hex and Emby numeric ids alike survive verbatim as TEXT. */
    public function testRemoteIdKeepsBothServersIdShapesVerbatim(): void
    {
        self::assertSame('f4d87cdf1d9ccb231f10155aa078e7c7', JellyfinFamilyItemMapper::remoteId('f4d87cdf1d9ccb231f10155aa078e7c7'));
        self::assertSame('218242', JellyfinFamilyItemMapper::remoteId('218242'), 'Emby ids are numeric strings');
        self::assertNull(JellyfinFamilyItemMapper::remoteId(''));
        self::assertNull(JellyfinFamilyItemMapper::remoteId(null));
    }

    // The two music traps

    /**
     * The trap that got STRONGER under re-measurement. On Jellyfin `ParentId ==
     * AlbumId` in 1000/1000, so a `ParentId` implementation looks flawless; on Emby it
     * is 0/1000 because `ParentId` is the physical folder and the album node is virtual.
     * This asserts the mapper ignores `ParentId` even when one is present and different.
     */
    public function testAlbumIdIsReadFromAlbumIdAndNeverFromParentId(): void
    {
        // Emby shape: ParentId is the containing folder, NOT the album.
        $embyTrack = ['AlbumId' => '83af3fd7b79aa2010e011a25707d63c7', 'ParentId' => '999999'];
        self::assertSame('83af3fd7b79aa2010e011a25707d63c7', JellyfinFamilyItemMapper::albumId($embyTrack));

        // Jellyfin shape: the two agree, and the answer must be the same either way.
        $jellyfinTrack = ['AlbumId' => 'abc123', 'ParentId' => 'abc123'];
        self::assertSame('abc123', JellyfinFamilyItemMapper::albumId($jellyfinTrack));

        // No AlbumId → no link, rather than falling back to the folder.
        self::assertNull(JellyfinFamilyItemMapper::albumId(['ParentId' => 'folder-id']));
    }

    /**
     * `ParentIndexNumber` (disc) is partial on BOTH servers. Jellyfin 80%, Emby 99%,
     * and neither defaults it, so the coalesce lives in the shared path.
     */
    public function testDiscNumberDefaultsToOneOnBothServersWhenAbsent(): void
    {
        self::assertSame(3, JellyfinFamilyItemMapper::discNumber(['ParentIndexNumber' => 3]));
        self::assertSame(1, JellyfinFamilyItemMapper::discNumber(['ParentIndexNumber' => 1]));
        self::assertSame(1, JellyfinFamilyItemMapper::discNumber([]), 'absent disc → 1, not null');
        self::assertSame(1, JellyfinFamilyItemMapper::discNumber(['ParentIndexNumber' => null]));
        self::assertSame(1, JellyfinFamilyItemMapper::discNumber(['ParentIndexNumber' => 0]));
    }

    public function testAlbumArtistComesFromAlbumArtistsFirstEntry(): void
    {
        $artist = JellyfinFamilyItemMapper::albumArtist([
            'AlbumArtists' => [['Name' => 'Michael Lee Jackson', 'Id' => 'fca662f548d2fd57668f954a06fb2201']],
            'AlbumArtist'  => 'Michael Lee Jackson',
        ]);

        self::assertSame('Michael Lee Jackson', $artist['title']);
        self::assertSame('fca662f548d2fd57668f954a06fb2201', $artist['remote_id']);
    }

    /** The flat `AlbumArtist` string is the fallback. A name with no id, never a crash. */
    public function testAlbumArtistFallsBackToTheFlatStringWithNoRemoteId(): void
    {
        $artist = JellyfinFamilyItemMapper::albumArtist(['AlbumArtist' => 'Various Artists']);

        self::assertSame('Various Artists', $artist['title']);
        self::assertNull($artist['remote_id']);

        $none = JellyfinFamilyItemMapper::albumArtist([]);
        self::assertNull($none['title']);
        self::assertNull($none['remote_id']);
    }

    // Media sources / edition title

    public function testMediaSourcesReturnsIdAndPathPairs(): void
    {
        $sources = JellyfinFamilyItemMapper::mediaSources([
            'Id'           => 'f4d87cdf1d9ccb231f10155aa078e7c7',
            'MediaSources' => [['Id' => 'f4d87cdf1d9ccb231f10155aa078e7c7', 'Path' => '/srv/library/media/Videos/Movies/x.mkv']],
        ]);

        self::assertCount(1, $sources);
        self::assertSame('f4d87cdf1d9ccb231f10155aa078e7c7', $sources[0]['id']);
        self::assertSame('/srv/library/media/Videos/Movies/x.mkv', $sources[0]['path']);
    }

    /** Emby prefixes the source id; it is still the right per-source key. */
    public function testMediaSourcesKeepsEmbysPrefixedSourceId(): void
    {
        $sources = JellyfinFamilyItemMapper::mediaSources([
            'Id'           => '218242',
            'MediaSources' => [['Id' => 'mediasource_218242', 'Path' => '/media/x.mkv']],
        ]);

        self::assertSame('mediasource_218242', $sources[0]['id']);
    }

    public function testMediaSourcesFallsBackToTheItemLevelPath(): void
    {
        $sources = JellyfinFamilyItemMapper::mediaSources(['Id' => 'abc', 'Path' => '/media/x.mkv']);

        self::assertCount(1, $sources);
        self::assertSame('abc', $sources[0]['id']);
        self::assertSame('/media/x.mkv', $sources[0]['path']);
    }

    public function testMediaSourcesIsEmptyWithoutAnyPath(): void
    {
        self::assertSame([], JellyfinFamilyItemMapper::mediaSources(['Id' => 'abc']));
        self::assertSame([], JellyfinFamilyItemMapper::mediaSources([]));
    }

    /**
     * With ONE source, `MediaSources[].Name` is the filename stem.
     * Mapping it unconditionally would fill `edition_title` with filenames for the whole
     * library. 0 of 800 sampled movies had more than one source, so null is the norm.
     */
    public function testEditionTitleIsNullForASingleSourceEvenThoughNameIsPopulated(): void
    {
        $singleSource = ['MediaSources' => [[
            'Id'   => 'x',
            'Path' => '/media/x.mkv',
            'Name' => 'All the Marbles (1981) {tmdb-30709} {imdb-tt0081964} [CMv1][WEBRip-1080p] -SEV',
        ]]];

        self::assertNull(JellyfinFamilyItemMapper::editionTitle($singleSource));
    }

    public function testEditionTitleIsUsedOnlyWhenSeveralSourcesExist(): void
    {
        $multi = ['MediaSources' => [
            ['Id' => 'a', 'Path' => '/media/a.mkv', 'Name' => "Director's Cut"],
            ['Id' => 'b', 'Path' => '/media/b.mkv', 'Name' => 'Theatrical'],
        ]];

        self::assertSame("Director's Cut", JellyfinFamilyItemMapper::editionTitle($multi));
    }

    // Null-tolerance where the servers diverge

    /**
     * Jellyfin sends `LocationType: "FileSystem"`; Emby omits the field entirely.
     * Absent must read as UNKNOWN, never as "the file is missing". A false negative
     * here would mark a whole Emby library as broken files.
     */
    public function testFileExistsIsUnknownWhenLocationTypeIsAbsentAsOnEmby(): void
    {
        self::assertTrue(JellyfinFamilyItemMapper::fileExists(['LocationType' => 'FileSystem']));
        self::assertFalse(JellyfinFamilyItemMapper::fileExists(['LocationType' => 'Virtual']));
        self::assertNull(JellyfinFamilyItemMapper::fileExists([]), 'Emby omits LocationType — unknown, not false');
        self::assertNull(JellyfinFamilyItemMapper::fileExists(['LocationType' => '']));
    }

    public function testGenresAreDedupedNonEmptyStrings(): void
    {
        self::assertSame(['Comedy', 'Drama'], JellyfinFamilyItemMapper::genres(['Genres' => ['Comedy', 'Drama', 'Comedy', '', '  ']]));
        self::assertSame([], JellyfinFamilyItemMapper::genres([]));
        self::assertSame([], JellyfinFamilyItemMapper::genres(['Genres' => 'Comedy']));
    }

    /**
     * Jellyfin sends free-text `Tags`; Emby exposes the same concept as named
     * `TagItems`. The shared labels column must accept both without duplicating names.
     */
    public function testLabelsMergeTheJellyfinAndEmbyShapes(): void
    {
        self::assertSame(
            ['road trip', 'wrestling', 'anime'],
            JellyfinFamilyItemMapper::labels([
                'Tags' => ['road trip', 'wrestling', 'road trip', ''],
                'TagItems' => [
                    ['Name' => 'anime', 'Id' => 7],
                    ['Name' => 'wrestling', 'Id' => 8],
                    ['Id' => 9],
                ],
            ]),
        );
        self::assertSame([], JellyfinFamilyItemMapper::labels([]));
    }

    /** Remote trailers count even when the server reports zero local trailers. */
    public function testTrailerPresenceUsesBothLocalAndRemoteEvidence(): void
    {
        self::assertTrue(JellyfinFamilyItemMapper::hasTrailer([
            'LocalTrailerCount' => 0,
            'RemoteTrailers' => [['Url' => 'https://example.test/trailer']],
        ]));
        self::assertTrue(JellyfinFamilyItemMapper::hasTrailer(['LocalTrailerCount' => 1]));
        self::assertFalse(JellyfinFamilyItemMapper::hasTrailer(['LocalTrailerCount' => 0, 'RemoteTrailers' => []]));
        self::assertFalse(JellyfinFamilyItemMapper::hasTrailer(['RemoteTrailers' => []]));
        self::assertNull(JellyfinFamilyItemMapper::hasTrailer([]));
    }

    /**
     * Jellyfin's `Trickplay` dictionary is an authoritative boolean when present;
     * Emby omits it, which must remain unknown rather than being guessed false.
     */
    public function testPreviewThumbnailPresenceDistinguishesFalseFromUnknown(): void
    {
        self::assertTrue(JellyfinFamilyItemMapper::hasPreviewThumbnails(['Trickplay' => ['320' => ['Width' => 320]]]));
        self::assertFalse(JellyfinFamilyItemMapper::hasPreviewThumbnails(['Trickplay' => []]));
        self::assertNull(JellyfinFamilyItemMapper::hasPreviewThumbnails([]));
        self::assertNull(JellyfinFamilyItemMapper::hasPreviewThumbnails(['Trickplay' => 'invalid']));
    }

    /** API chapters are sourced from the media item; an empty/absent list has no source. */
    public function testChapterSourceIsMediaOnlyWhenChaptersExist(): void
    {
        self::assertSame('media', JellyfinFamilyItemMapper::chapterSource([
            'Chapters' => [['StartPositionTicks' => 0, 'Name' => 'Chapter 1']],
        ]));
        self::assertNull(JellyfinFamilyItemMapper::chapterSource(['Chapters' => []]));
        self::assertNull(JellyfinFamilyItemMapper::chapterSource([]));
    }

    public function testFirstStudioAndTaglineReadTheirCollectionShapes(): void
    {
        $item = [
            'Studios'  => [['Name' => 'Metro-Goldwyn-Mayer', 'Id' => 'f215ff226e8168c664177fa955593aac'], ['Name' => 'Aldrich Company']],
            'Taglines' => ['The California Dolls and their best friend Harry'],
        ];

        self::assertSame('Metro-Goldwyn-Mayer', JellyfinFamilyItemMapper::firstStudio($item));
        self::assertSame('The California Dolls and their best friend Harry', JellyfinFamilyItemMapper::firstTagline($item));
        self::assertNull(JellyfinFamilyItemMapper::firstStudio([]));
        self::assertNull(JellyfinFamilyItemMapper::firstTagline([]));
        self::assertNull(JellyfinFamilyItemMapper::firstTagline(['Taglines' => []]));
    }

    /** Whitespace does not become stored metadata or an opaque identifier. */
    public function testWhitespaceIsRemovedFromMappedStrings(): void
    {
        self::assertSame('tt42', JellyfinFamilyItemMapper::externalIds(['ProviderIds' => ['Imdb' => ' tt42 ']])['imdb_id']);
        self::assertSame('guid', JellyfinFamilyItemMapper::providerId(['ProviderIds' => ['MusicBrainzAlbum' => ' guid ']], 'MusicBrainzAlbum'));
        self::assertSame('42', JellyfinFamilyItemMapper::remoteId(' 42 '));
        self::assertNull(JellyfinFamilyItemMapper::remoteId('   '));
        self::assertSame(['title' => 'Artist', 'remote_id' => null], JellyfinFamilyItemMapper::albumArtist(['AlbumArtist' => ' Artist ']));
        self::assertSame(['title' => 'Artist', 'remote_id' => '42'], JellyfinFamilyItemMapper::albumArtist(['AlbumArtists' => [['Name' => ' Artist ', 'Id' => ' 42 ']]]));
        self::assertSame(['tag'], JellyfinFamilyItemMapper::labels(['Tags' => ['tag'], 'TagItems' => [['Name' => ' tag '], ['Name' => '   '], ['Name' => 'tag']]]));
        self::assertSame('Studio', JellyfinFamilyItemMapper::firstStudio(['Studios' => [['Name' => ' Studio ']]]));
        self::assertNull(JellyfinFamilyItemMapper::firstStudio(['Studios' => 'invalid']));
        self::assertSame('Tagline', JellyfinFamilyItemMapper::firstTagline(['Taglines' => [' Tagline ']]));
        self::assertNull(JellyfinFamilyItemMapper::firstTagline(['Taglines' => ['   ']]));
        self::assertNull(JellyfinFamilyItemMapper::fileExists(['LocationType' => '   ']));
        self::assertFalse(JellyfinFamilyItemMapper::fileExists(['LocationType' => ' virtual ']));
        self::assertSame('Title', JellyfinFamilyItemMapper::nonEmptyString(['Name' => ' Title '], 'Name'));
        self::assertNull(JellyfinFamilyItemMapper::nonEmptyString(['Name' => '   '], 'Name'));
    }

    /** Provider aliases preserve the first reported value and reject nonpositive numeric ids. */
    public function testProviderAliasesKeepTheFirstValueAndPositiveIds(): void
    {
        self::assertSame([
            'tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => 'first', 'tvmaze_id' => 1,
        ], JellyfinFamilyItemMapper::externalIds([
            'ProviderIds' => ['Tmdb' => '0', 'Tvdb' => '-1', 'IMDB' => 'first', 'Imdb' => 'second', 'TV Maze' => '1'],
        ]));
    }

    /** Every usable source reaches the file rows, with the item id as the missing-source-id fallback. */
    public function testMultipleSourcesPreservePathsAndSourceIdentities(): void
    {
        $item = [
            'Id' => ' item ', 'Path' => ' /fallback.mkv ', 'LocationType' => 'FileSystem',
            'MediaSources' => [
                ['Id' => ' source ', 'Path' => ' /one.mkv ', 'Name' => ' Cut '],
                ['Path' => ' /two.mkv '],
                ['Id' => 'bad', 'Path' => '   '],
                'invalid',
            ],
        ];
        self::assertSame([
            ['id' => 'source', 'path' => '/one.mkv'],
            ['id' => 'item', 'path' => '/two.mkv'],
        ], JellyfinFamilyItemMapper::mediaSources($item));
        self::assertSame('Cut', JellyfinFamilyItemMapper::editionTitle($item));
        $files = JellyfinFamilyItemMapper::files($item, 'library');
        self::assertSame(['/one.mkv', '/two.mkv'], array_column($files, 'path'));
        self::assertSame(['source', 'item'], array_column(array_column($files, 'data'), 'remote_file_id'));
        self::assertSame(['Cut', 'Cut'], array_column(array_column($files, 'data'), 'edition_title'));
        self::assertSame([['id' => 'item', 'path' => '/fallback.mkv']], JellyfinFamilyItemMapper::mediaSources([
            'Id' => 'item', 'Path' => ' /fallback.mkv ', 'MediaSources' => [['Path' => '   ']],
        ]));
        self::assertSame([], JellyfinFamilyItemMapper::mediaSources(['MediaSources' => [['Path' => '/one.mkv']]]));
    }

    /** Title rows expose the shared kind and artwork mask at both video grains. */
    public function testTitleKindsAndArtworkMasksReachMappedRows(): void
    {
        self::assertSame(7, JellyfinFamilyItemMapper::artworkFlags([
            'ImageTags' => ['Primary' => 'poster', 'Banner' => 'banner'], 'BackdropImageTags' => ['fanart'],
        ]));
        self::assertSame(0, JellyfinFamilyItemMapper::artworkFlags(['ImageTags' => 'bad', 'BackdropImageTags' => 'bad']));
        foreach (['Movie' => 'movie', 'Series' => 'series', 'Unknown' => null] as $type => $kind) {
            $row = JellyfinFamilyItemMapper::videoTitleData(['Id' => '42', 'Type' => $type, 'ImageTags' => ['Primary' => 'poster']], 'library');
            self::assertArrayHasKey('library_type', $row);
            self::assertSame($kind, ($row['library_type'] ?? null));
            self::assertArrayHasKey('artwork_flags', $row);
            self::assertSame(1, ($row['artwork_flags'] ?? null));
            self::assertSame('42', $row['remote_id']);
            self::assertArrayHasKey('remote_library_id', $row);
            self::assertSame('library', ($row['remote_library_id'] ?? null));
        }
        $row = JellyfinFamilyItemMapper::albumTitleData([
            'Id' => '43', 'ProviderIds' => ['MusicBrainzAlbum' => 'mb-album'],
            'PresentationUniqueKey' => 'presentation', 'ImageTags' => ['Banner' => 'banner'],
        ], 'music');
        self::assertArrayHasKey('guid', $row);
        self::assertSame('mb-album', ($row['guid'] ?? null));
        self::assertArrayHasKey('artwork_flags', $row);
        self::assertSame(2, ($row['artwork_flags'] ?? null));
        self::assertArrayHasKey('library_type', $row);
        self::assertSame('album', ($row['library_type'] ?? null));
        $fallbackAlbum = JellyfinFamilyItemMapper::albumTitleData(['PresentationUniqueKey' => 'presentation'], 'music');
        self::assertArrayHasKey('guid', $fallbackAlbum);
        self::assertSame('presentation', ($fallbackAlbum['guid'] ?? null));
        $track = JellyfinFamilyItemMapper::trackData([
            'Id' => '44', 'ProviderIds' => ['MusicBrainzTrack' => 'mb-track'], 'PresentationUniqueKey' => 'presentation',
        ], 'music');
        self::assertSame('44', $track['remote_id']);
        self::assertArrayHasKey('guid', $track);
        self::assertSame('mb-track', ($track['guid'] ?? null));
        $fallbackTrack = JellyfinFamilyItemMapper::trackData(['PresentationUniqueKey' => 'presentation'], 'music');
        self::assertArrayHasKey('guid', $fallbackTrack);
        self::assertSame('presentation', ($fallbackTrack['guid'] ?? null));
    }

    /** A season keeps the number the server shows it as, which the listing's `IndexNumber` carries. */
    public function testASeasonKeepsItsNumber(): void
    {
        self::assertSame(2, JellyfinFamilyItemMapper::volumeData('s2', ['Id' => 's2', 'Name' => 'Season 2', 'IndexNumber' => 2], 'tv')['volume_number'] ?? null);
        self::assertSame(0, JellyfinFamilyItemMapper::volumeData('s0', ['Id' => 's0', 'Name' => 'Specials', 'IndexNumber' => 0], 'tv')['volume_number'] ?? null);
        self::assertNull(JellyfinFamilyItemMapper::volumeData('s', [], 'tv')['volume_number'] ?? null, 'A season the listing did not return has no number.');
    }

    /**
     * A series keeps the order the server sets for it, `DisplayOrder`, as the Episode Order of its
     * group, and its library's default, an empty `DisplayOrder`, is no order. The orders the episode
     * order chain knows by kind keep their kind, and every other is an alternate order, named.
     */
    public function testASeriesKeepsTheOrderItsServerSetsForIt(): void
    {
        $order = static fn(?string $displayOrder): array => array_intersect_key(
            JellyfinFamilyItemMapper::videoTitleData(['Id' => '1', 'Type' => 'Series'] + ($displayOrder === null ? [] : ['DisplayOrder' => $displayOrder]), 'tv'),
            array_flip(['episode_order', 'remote_episode_order', 'remote_episode_order_name']),
        );

        self::assertSame(['episode_order' => 'dvd', 'remote_episode_order' => 'dvd', 'remote_episode_order_name' => 'DVD'], $order('dvd'));
        self::assertSame(['episode_order' => 'aired', 'remote_episode_order' => 'Aired', 'remote_episode_order_name' => 'Aired'], $order('Aired'));
        self::assertSame(['episode_order' => 'absolute', 'remote_episode_order' => 'absolute', 'remote_episode_order_name' => 'Absolute'], $order('absolute'));
        self::assertSame(['episode_order' => 'aired', 'remote_episode_order' => 'originalAirDate', 'remote_episode_order_name' => 'Original Air Date'], $order('originalAirDate'));
        self::assertSame(['episode_order' => 'alternate', 'remote_episode_order' => 'storyArc', 'remote_episode_order_name' => 'Story Arc'], $order('storyArc'));
        self::assertSame(['episode_order' => 'alternate', 'remote_episode_order' => 'altdvd', 'remote_episode_order_name' => 'Alternate DVD'], $order('altdvd'));
        self::assertSame(['episode_order' => null, 'remote_episode_order' => null, 'remote_episode_order_name' => null], $order(''));
        self::assertSame(['episode_order' => null, 'remote_episode_order' => null, 'remote_episode_order_name' => null], $order(null));
        $movie = JellyfinFamilyItemMapper::videoTitleData(['Id' => '2', 'Type' => 'Movie', 'DisplayOrder' => 'dvd'], 'movies');
        self::assertNull($movie['episode_order'] ?? null, 'A movie has no episodes to order.');
    }

    /**
     * Emby answers Aired for every series that sets no order, which guest 687 measured on all 86
     * of its series, so Aired from Emby is no order of the show's own, and the series' other
     * orders still count.
     */
    public function testEmbysAiredIsItsDefaultAndNoOrderOfTheShowsOwn(): void
    {
        $emby = static fn(string $displayOrder): ?string => JellyfinFamilyItemMapper::videoTitleData(['Id' => '1', 'Type' => 'Series', 'DisplayOrder' => $displayOrder], 'tv', airedIsDefault: true)['episode_order'] ?? null;

        self::assertNull($emby('Aired'));
        self::assertSame('dvd', $emby('Dvd'));
        self::assertSame('absolute', $emby('Absolute'));
        self::assertSame('aired', JellyfinFamilyItemMapper::videoTitleData(['Id' => '1', 'Type' => 'Series', 'DisplayOrder' => 'aired'], 'tv')['episode_order'] ?? null, 'Jellyfin leaves the order empty unless one is set.');
    }

    /**
     * Jellyfin names its Alternate DVD order `altdvd`, as its web client posts it, which the lab
     * read on Jellyfin 10.11.11, so the name a person reads is Alternate DVD and not the value.
     */
    public function testJellyfinsAlternateDvdOrderIsAltdvd(): void
    {
        $data = JellyfinFamilyItemMapper::videoTitleData(['Id' => '1', 'Type' => 'Series', 'DisplayOrder' => 'altdvd'], 'tv');

        self::assertSame('Alternate DVD', $data['remote_episode_order_name'] ?? null);
    }

    /**
     * Every series lists the orders its server offers under Display order, in the shape Plex's
     * shows keep, whether it sets one or not. Jellyfin and Emby each offer one fixed list, which no
     * answer of theirs holds, so it is the server type's own. Only the empty value, Aired, ties to
     * one of TMDB's orders, because Jellyfin's other values name a type of episode group and no
     * answer says which group, and a value names one of TheTVDB's season types where it is one.
     */
    public function testASeriesListsTheOrdersItsServerOffers(): void
    {
        $listed = static fn(array $item, bool $emby): array => Json::decodeArrayOrEmpty(
            (string) (JellyfinFamilyItemMapper::videoTitleData(['Id' => '1', 'Type' => 'Series'] + $item, 'tv', airedIsDefault: $emby)['remote_episode_orders_json'] ?? ''),
        );

        $jellyfin = $listed([], false);
        self::assertSame(['', 'originalAirDate', 'absolute', 'dvd', 'digital', 'storyArc', 'production', 'tv', 'alternate', 'regional', 'altdvd'], array_column($jellyfin, 'id'));
        self::assertSame(['id' => '', 'name' => 'Aired', 'tmdb' => 'aired', 'tvdb' => 'aired'], $jellyfin[0]);
        self::assertSame(['id' => 'dvd', 'name' => 'DVD', 'tmdb' => '', 'tvdb' => 'dvd', 'tmdbGroup' => 'dvd'], $jellyfin[3], 'Jellyfin shows the DVD group of TMDB for its DVD.');
        self::assertSame(['id' => 'storyArc', 'name' => 'Story Arc', 'tmdb' => ''], $jellyfin[5]);
        self::assertSame(['id' => 'altdvd', 'name' => 'Alternate DVD', 'tmdb' => '', 'tvdb' => 'altdvd'], $jellyfin[10]);
        self::assertSame($jellyfin, $listed(['DisplayOrder' => 'absolute'], false), 'A series with an order of its own lists the same.');
        self::assertSame([
            ['id' => '', 'name' => 'Aired', 'tmdb' => 'aired', 'tvdb' => 'aired'],
            ['id' => 'Absolute', 'name' => 'Absolute', 'tmdb' => '', 'tvdb' => 'absolute'],
            ['id' => 'Dvd', 'name' => 'DVD', 'tmdb' => '', 'tvdb' => 'dvd'],
        ], $listed(['DisplayOrder' => 'Aired'], true));
        self::assertNull(JellyfinFamilyItemMapper::videoTitleData(['Id' => '2', 'Type' => 'Movie'], 'movies')['remote_episode_orders_json'] ?? null, 'A movie has no episodes to order.');
    }
}
