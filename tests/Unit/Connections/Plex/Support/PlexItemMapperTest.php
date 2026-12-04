<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Support;

use App\Connections\Plex\Support\PlexItemMapper;
use App\MetadataProvider\Models\EpisodeOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlexItemMapperTest extends TestCase
{
    /** Volume rows preserve the section, identity, the season's number, description, and independent timestamps. */
    public function testVolumesKeepTheirIdentityAndDescriptiveFields(): void
    {
        self::assertSame([
            'remote_id' => '7',
            'remote_library_id' => '4',
            'guid' => 'plex://season/7',
            'volume_number' => 3,
            'title' => 'Season Seven',
            'summary' => 'Season summary.',
            'remote_added_at' => '1970-01-01 00:00:01',
            'remote_updated_at' => '1970-01-01 00:00:02',
        ], PlexItemMapper::volumeData(7, [
            'guid' => 'plex://season/7', 'index' => 3, 'title' => 'Season Seven', 'summary' => 'Season summary.',
            'addedAt' => 1, 'updatedAt' => 2,
        ], '4'));
        self::assertNull(PlexItemMapper::volumeData(8, [], '4')['volume_number'] ?? null, 'A season the listing did not return has no number.');
    }

    /** Leaf rows preserve entry fields and keep missing attributes nullable. */
    public function testEntriesKeepLeafFieldsAndNullableMissingValues(): void
    {
        self::assertSame([
            'remote_id' => '1', 'remote_library_id' => '4', 'guid' => 'plex://episode/1',
            'tmdb_id' => 101, 'tvdb_id' => 202, 'imdb_id' => 'tt303',
            'title' => 'Pilot', 'group_number' => 3, 'member_number' => 7,
            'originally_available_at' => '2026-01-02', 'rating_audience' => 8.25,
            'summary' => 'Episode summary.', 'chapter_source' => 'media',
            'remote_added_at' => '1970-01-01 00:00:01', 'remote_updated_at' => '1970-01-01 00:00:02',
        ], PlexItemMapper::entryData([
            'ratingKey' => 1, 'guid' => 'plex://episode/1', 'title' => 'Pilot',
            'Guid' => [['id' => 'imdb://tt303'], ['id' => 'tmdb://101'], ['id' => 'tvdb://202']],
            'parentIndex' => 3, 'index' => 7, 'originallyAvailableAt' => '2026-01-02',
            'audienceRating' => 8.25, 'summary' => 'Episode summary.', 'chapterSource' => 'media',
            'addedAt' => 1, 'updatedAt' => 2,
        ], '4'));
        $empty = PlexItemMapper::entryData([], null);
        self::assertSame('0', $empty['remote_id']);
        unset($empty['remote_id']);
        self::assertSame(array_fill_keys(array_keys($empty), null), $empty);
        self::assertSame('0', PlexItemMapper::albumTitleData([], [], null)['remote_id']);
    }

    /** Every part preserves its parent media, file identity, disk flags, and item timestamps. */
    public function testEveryMediaPartRetainsItsOwnIdentityAndFlags(): void
    {
        $files = PlexItemMapper::files([
            'ratingKey' => 1, 'addedAt' => 1, 'updatedAt' => 2,
            'Media' => [
                ['id' => 21, 'Part' => [
                    ['id' => 31, 'file' => '/media/a.mkv', 'exists' => 0, 'accessible' => 1, 'hasThumbnail' => '1'],
                    ['id' => 32, 'file' => '/media/b.mkv', 'exists' => 1, 'accessible' => 0, 'hasThumbnail' => '0'],
                ]],
                ['id' => 22, 'Part' => [['file' => '/media/c.mkv']]],
            ],
        ], 'Extended', '4');
        self::assertCount(3, $files);
        self::assertSame(['/media/a.mkv', '/media/b.mkv', '/media/c.mkv'], array_column($files, 'path'));
        foreach ($files as $index => $file) {
            self::assertSame([
                'remote_id' => '1', 'remote_media_id' => $index === 2 ? '22' : '21',
                'remote_file_id' => ['31', '32', '0'][$index], 'remote_library_id' => '4',
                'edition_title' => 'Extended', 'file_exists' => [false, true, null][$index],
                'file_accessible' => [true, false, null][$index],
                'has_preview_thumbnails' => [true, false, null][$index],
                'remote_added_at' => '1970-01-01 00:00:01', 'remote_updated_at' => '1970-01-01 00:00:02',
            ], $file['data']);
        }
        self::assertSame('0', PlexItemMapper::files(['Media' => [['Part' => [[]]]]], null, null)[0]['data']['remote_id'] ?? null);
    }

    /** Tag lookups omit unusable IDs and preserve every trimmed name. */
    public function testTagLookupsRequirePositiveIdsAndTrimEveryName(): void
    {
        $item = ['Label' => [
            'malformed',
            ['id' => 1, 'tag' => ' First '], ['id' => 2, 'tag' => 'Second'],
            ['id' => 0, 'tag' => 'Zero'], ['id' => -1, 'tag' => 'Negative'],
            ['tag' => 'Missing'], ['id' => 3, 'tag' => ' '], 'malformed',
        ]];
        self::assertSame([1 => 'First', 2 => 'Second'], PlexItemMapper::tagIdNames($item, 'Label'));
        self::assertSame(['First', 'Second', 'Zero', 'Negative', 'Missing'], PlexItemMapper::tagNames($item, 'Label'));
        foreach ([null, '', 0, -1] as $missing) {
            self::assertNull(PlexItemMapper::remoteId($missing));
        }
        self::assertSame('1', PlexItemMapper::remoteId(1));
    }

    /** Empty IMDb suffixes remain null while a one-character suffix remains an ID. */
    public function testEmptyImdbIdsRemainNullAndOneCharacterIdsRemainPresent(): void
    {
        self::assertNull(PlexItemMapper::extractExternalIds(['Guid' => [['id' => 'imdb://']]])['imdb_id']);
        self::assertSame('x', PlexItemMapper::extractExternalIds(['Guid' => [['id' => 'imdb://x']]])['imdb_id']);
    }

    /** Provider ratings round in both directions and skip unusable rows without ending the list. */
    public function testRatingsRoundFractionsAndContinuePastMalformedRows(): void
    {
        self::assertSame(['imdb' => 8.2, 'tmdb' => null, 'rt_critic' => 83, 'rt_audience' => 82], PlexItemMapper::extractRatings([
            'Rating' => [
                ['image' => 'imdb://invalid', 'value' => null],
                ['image' => 'imdb://rating', 'value' => 8.2],
                ['image' => 'rottentomatoes://critic', 'type' => 'critic', 'value' => 8.26],
                ['image' => 'rottentomatoes://audience', 'type' => 'audience', 'value' => 8.24],
            ],
        ]));
        self::assertSame(['imdb' => null, 'tmdb' => null, 'rt_critic' => 82, 'rt_audience' => 83], PlexItemMapper::extractRatings([
            'Rating' => [
                ['image' => 'rottentomatoes://critic', 'type' => 'critic', 'value' => 8.24],
                ['image' => 'rottentomatoes://audience', 'type' => 'audience', 'value' => 8.26],
            ],
        ]));
    }

    public function testExtractExternalIdsParsesGuidPrefixes(): void
    {
        $ids = PlexItemMapper::extractExternalIds([
            'Guid' => [
                ['id' => 'tmdb://603'],
                ['id' => 'tvdb://1234'],
                ['id' => 'imdb://tt0133093'],
                ['id' => 'plex://movie/abc'],
            ],
        ]);
        self::assertSame(603, $ids['tmdb_id']);
        self::assertSame(1234, $ids['tvdb_id']);
        self::assertSame('tt0133093', $ids['imdb_id']);
    }

    /**
     * Plex's NFO agent reads the NFO files a Sonarr that serves another source's data writes, with
     * the stand-ins it keeps in the TheTVDB id field, which TheTVDB never issued.
     */
    public function testExtractExternalIdsLeaveOutATvdbIdTheTvdbNeverIssued(): void
    {
        foreach (['1000012345', '180000001', '100000000'] as $standIn) {
            $ids = PlexItemMapper::extractExternalIds(['Guid' => [['id' => 'tmdb://12345'], ['id' => 'tvdb://' . $standIn]]]);
            self::assertNull($ids['tvdb_id'], $standIn);
            self::assertSame(12345, $ids['tmdb_id']);
        }
        self::assertSame(99999999, PlexItemMapper::extractExternalIds(['Guid' => [['id' => 'tvdb://99999999']]])['tvdb_id']);
    }

    public function testExtractExternalIdsDefaultsToNullWhenAbsent(): void
    {
        $ids = PlexItemMapper::extractExternalIds(['title' => 'No guids']);
        self::assertNull($ids['tmdb_id']);
        self::assertNull($ids['tvdb_id']);
        self::assertNull($ids['imdb_id']);
    }

    public function testExtractRatingsMapsProvidersAndScalesRottenTomatoes(): void
    {
        $ratings = PlexItemMapper::extractRatings([
            'Rating' => [
                ['image' => 'imdb://image.rating', 'type' => 'audience', 'value' => 8.5],
                ['image' => 'themoviedb://image.rating', 'type' => 'audience', 'value' => 7.8],
                ['image' => 'rottentomatoes://image.rating.ripe', 'type' => 'critic', 'value' => 9.3],
                ['image' => 'rottentomatoes://image.rating.upright', 'type' => 'audience', 'value' => 8.8],
            ],
        ]);
        self::assertSame(8.5, $ratings['imdb']);
        self::assertSame(7.8, $ratings['tmdb']);
        // RT arrives 0–10, stored 0–100 via (int) round(value * 10).
        self::assertSame(93, $ratings['rt_critic']);
        self::assertSame(88, $ratings['rt_audience']);
    }

    public function testExtractRatingsSkipsNullValues(): void
    {
        $ratings = PlexItemMapper::extractRatings([
            'Rating' => [['image' => 'imdb://x', 'type' => 'audience', 'value' => null]],
        ]);
        self::assertNull($ratings['imdb']);
    }

    public function testExtractMarkersReadsIntroAndCreditsFromTheMarkerArray(): void
    {
        // Shape taken verbatim from a live includeMarkers=1 response.
        $markers = PlexItemMapper::extractMarkers([
            'Marker' => [
                ['id' => 73794, 'type' => 'credits', 'final' => true, 'startTimeOffset' => 2442563],
                ['id' => 73795, 'type' => 'intro', 'startTimeOffset' => 128],
            ],
        ]);

        self::assertTrue($markers['intro']);
        self::assertTrue($markers['credits']);
    }

    public function testExtractMarkersReportsFalseForATypeThatIsNotPresent(): void
    {
        $markers = PlexItemMapper::extractMarkers([
            'Marker' => [['type' => 'intro']],
        ]);

        self::assertTrue($markers['intro']);
        self::assertFalse($markers['credits'], 'An episode with only an intro marker has no credits marker.');
    }

    /**
     * A marker-enabled response with no Marker[] means the episode has none.
     * So both flags are answered `false`, never left null. (Callers must not hand this
     * a plain listing item, where Marker[] is always absent regardless.)
     */
    public function testExtractMarkersAnswersFalseRatherThanNullWhenTheArrayIsAbsent(): void
    {
        $markers = PlexItemMapper::extractMarkers(['ratingKey' => 1]);

        self::assertFalse($markers['intro']);
        self::assertFalse($markers['credits']);
    }

    public function testExtractMarkersIgnoresUnknownTypesAndMalformedEntries(): void
    {
        $markers = PlexItemMapper::extractMarkers([
            'Marker' => [['type' => 'commercial'], 'junk', ['type' => ' INTRO ']],
        ]);

        self::assertTrue($markers['intro'], 'Type matching is trimmed and case-insensitive.');
        self::assertFalse($markers['credits']);
    }

    public function testEpochConvertsUnixSecondsToCanonicalDatetime(): void
    {
        // 2021-10-22 00:00:00 UTC
        self::assertSame('2021-10-22 00:00:00', PlexItemMapper::epoch(1634860800));
    }

    public function testEpochReturnsNullForMissingOrNonPositive(): void
    {
        self::assertNull(PlexItemMapper::epoch(null));
        self::assertNull(PlexItemMapper::epoch(0));
        self::assertNull(PlexItemMapper::epoch(''));
    }

    /** An episode Plex has not matched keeps the ids of the match it lost, which are stale. */
    public function testAnUnmatchedEpisodeStoresNoIds(): void
    {
        $entry = PlexItemMapper::entryData(['ratingKey' => 1, 'guid' => 'local://11549', 'Guid' => [['id' => 'tmdb://101'], ['id' => 'tvdb://202']]], '4');

        self::assertSame('local://11549', $entry['guid'] ?? null);
        self::assertSame([null, null, null], [$entry['tmdb_id'] ?? null, $entry['tvdb_id'] ?? null, $entry['imdb_id'] ?? null]);
    }

    /**
     * Episodes of NFO libraries and of custom agents that hold Plex Series and Plex NFO Series, as
     * Plex 1.43.3 sent them on 2026-11-23. Their GUIDs and Guid children are the lab's recordings.
     *
     * @return iterable<string, array{string, list<string>, array{int|null, int|null, string|null}}>
     */
    public static function recordedEpisodes(): iterable
    {
        $nfo = 'tv.plex.agents.nfo.series://episode/';
        $show = ['tvdb://78874', 'tmdb://1437', 'imdb://tt0303461'];

        yield 'NFO alone, an id of its own' => [$nfo . 'tvdb_297989', ['tvdb://297989', 'tmdb://1048594'], [1048594, 297989, null]];
        yield 'NFO alone, another kind as the default' => [$nfo . 'tmdb_1048594', ['tvdb://297989', 'tmdb://1048594', 'tvmaze://7', 'sonarr://55'], [1048594, 297989, null]];
        yield 'NFO alone, an untyped id' => [$nfo . '8000001', [], [null, null, null]];
        yield 'NFO alone, no id of its own' => [$nfo . 'tvdb_78874_1_2', $show, [null, null, null]];
        yield 'NFO alone, a special with no id of its own' => [$nfo . 'tvdb_78874_0_1', $show, [null, null, null]];
        yield 'NFO alone, no id of its own in a show with an untyped one' => [$nfo . '78874_1_1', $show, [null, null, null]];
        yield 'NFO alone, no id anywhere' => [$nfo . 'NFO%20Firefly_1_1', [], [null, null, null]];
        yield 'NFO first, Plex second, the same episode' => [$nfo . 'tvdb_297989', ['tvdb://297989', 'tmdb://1048594', 'imdb://tt0579539', 'plex://episode/5d9c127e4eefaa001f6449c2'], [null, 297989, null]];
        yield 'NFO first, Plex second, another episode' => [$nfo . 'tvdb_6000101', ['tvdb://6000101', 'imdb://tt29433358', 'tmdb://4332746', 'tvdb://9668060', 'plex://episode/6426d3e50cbe44f6f9c9db05'], [null, 6000101, null]];
        yield 'NFO first, Plex second, no id of its own' => [$nfo . 'tvdb_78874_1_2', [...$show, 'imdb://tt0579528', 'tmdb://1048595', 'tvdb://297990', 'plex://episode/5d9c127e4eefaa001f6449b6'], [null, null, null]];
        yield 'NFO first, Plex second, no NFO' => ['local://7110', ['imdb://tt0579532', 'tmdb://1048598', 'tvdb://297991', 'plex://episode/5d9c127e2df347001e41c8f3'], [null, null, null]];
        yield 'Plex first, NFO second, the same episode' => ['plex://episode/5d9c127e4eefaa001f6449c2', ['imdb://tt0579539', 'tmdb://1048594', 'tvdb://297989', $nfo . 'tvdb_297989'], [1048594, 297989, 'tt0579539']];
        yield 'Plex first, NFO second, another episode' => ['plex://episode/5d9c127e2df347001e41c913', ['imdb://tt0579530', 'tmdb://1048599', 'tvdb://297992', 'tvdb://7000004', $nfo . 'tvdb_7000004'], [null, 297992, null]];
        yield "Plex first, NFO second, its show's ids" => ['plex://episode/5d9c127e4eefaa001f6449b6', ['imdb://tt0579528', 'tmdb://1048595', 'tvdb://297990', ...$show, $nfo . 'tvdb_78874_1_2'], [1048595, 297990, 'tt0579528']];
        yield 'Plex first, NFO second, no NFO' => ['plex://episode/5d9c127e2df347001e41c8f3', ['imdb://tt0579532', 'tmdb://1048598', 'tvdb://297991'], [1048598, 297991, 'tt0579532']];
    }

    /**
     * @param list<string> $children
     * @param array{int|null, int|null, string|null} $expected
     */
    #[DataProvider('recordedEpisodes')]
    public function testAnEpisodeKeepsOnlyTheIdsItsOwnAgentSent(string $guid, array $children, array $expected): void
    {
        $entry = PlexItemMapper::entryData(['ratingKey' => 1, 'type' => 'episode', 'guid' => $guid, 'Guid' => array_map(static fn(string $id): array => ['id' => $id], $children)], '4');

        self::assertSame($guid, $entry['guid'] ?? null);
        self::assertSame($expected, [$entry['tmdb_id'] ?? null, $entry['tvdb_id'] ?? null, $entry['imdb_id'] ?? null]);
    }

    /** What cannot be told is not kept: two ids of one kind from one provider, or from two others. */
    public function testTwoIdsOfOneKindThatNoProviderExplainsAreNotKept(): void
    {
        $ids = static fn(string $guid, string ...$children): array => PlexItemMapper::extractExternalIds([
            'guid' => $guid, 'Guid' => array_map(static fn(string $id): array => ['id' => $id], $children),
        ], isEntry: true);

        self::assertSame(['tmdb_id' => 101, 'tvdb_id' => null, 'imdb_id' => null], $ids('plex://episode/1', 'tvdb://1', 'tvdb://2', 'tmdb://101'));
        self::assertSame(['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null], $ids('plex://episode/1', 'tvdb://1', 'tvdb://2', 'tmdb://101', 'tv.lab.a://episode/1', 'tv.lab.b://episode/2'));
        self::assertSame(['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null], $ids('plex://episode/1', 'tvdb://1', 'tvdb://2', 'tvdb://3', 'tv.lab.a://episode/1'));
        self::assertSame(['tmdb_id' => null, 'tvdb_id' => 1, 'imdb_id' => null], $ids('tv.lab.a://episode/1', 'tvdb://1', 'tvdb://2', 'tmdb://101', 'plex://episode/1'));
        self::assertSame(1, $ids('plex://episode/1', 'tvdb://1', 'tvdb://1')['tvdb_id'], 'An id sent twice is one id.');
        self::assertSame(['tmdb_id' => 101, 'tvdb_id' => null, 'imdb_id' => null], $ids('plex://episode/1', 'tvdb://', 'tmdb://101', 'tvmaze://7'));
        // The GUID of an NFO item stays behind when only its children changed, so it names no id the item still has.
        self::assertSame(2, $ids('tv.plex.agents.nfo.series://episode/tvdb_1', 'tvdb://2')['tvdb_id']);
    }

    /** A second provider finds a title by its ids, so a title keeps what nothing contradicts. */
    public function testATitleOfACustomAgentKeepsTheIdsNothingContradicts(): void
    {
        $title = static fn(string $guid, string ...$children): array => PlexItemMapper::titleData([
            'ratingKey' => 1, 'type' => 'show', 'guid' => $guid, 'Guid' => array_map(static fn(string $id): array => ['id' => $id], $children),
        ], '4');

        $same = $title('tv.plex.agents.nfo.movie://movie/tmdb_16320', 'tmdb://16320', 'imdb://tt0379786', 'tvdb://2337', 'plex://movie/5d77683f6f4521001ea9dc53');
        self::assertSame([16320, 2337, 'tt0379786'], [$same['tmdb_id'] ?? null, $same['tvdb_id'] ?? null, $same['imdb_id'] ?? null]);
        $other = $title('tv.plex.agents.nfo.series://show/tvdb_78874', 'tvdb://78874', 'tmdb://9', 'imdb://tt9', 'tvdb://99', 'plex://show/9');
        self::assertSame([null, 78874, null], [$other['tmdb_id'] ?? null, $other['tvdb_id'] ?? null, $other['imdb_id'] ?? null]);
        $season = PlexItemMapper::extractExternalIds(['guid' => 'tv.plex.agents.nfo.series://season/tvdb_78874_1', 'Guid' => [['id' => 'tvdb://78874'], ['id' => 'tvdb://15791']]]);
        self::assertSame(['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null], $season, "A season of an NFO library carries its show's ids.");
    }

    /**
     * The order ids are an open list, and each keeps Plex's own name for it. Measured on Plex
     * 1.43.5 on 2026-11-23.
     *
     * @param string|null $name The name stored, or null when the id names none in the show's list.
     */
    #[DataProvider('showOrders')]
    public function testAShowsOwnOrderKeepsPlexsIdAndNameAndMapsOntoTheApps(string $id, EpisodeOrder $order, ?string $group, ?string $name): void
    {
        $choices = ':Library default|tmdbAiring:The Movie Database (Aired)|tvdbAiring:TheTVDB (Aired)|tvdbAbsolute:TheTVDB (Absolute)|tvdbDvd:TheTVDB (Streaming)'
            . '|tvdbUsAiring:TheTVDB (US Airing)|tvdbNetflix:TheTVDB (Netflix: Part 1)|tmdbGroup-0123456789abcdef01234567:The Movie Database (Seasons)';

        self::assertSame([
            'episode_order'             => $order->value,
            'episode_order_group'       => $group,
            'remote_episode_order'      => $id,
            'remote_episode_order_name' => $name ?? $id,
        ], array_diff_key(PlexItemMapper::episodeOrder(self::showWithOrder($id, $choices)) ?? [], ['remote_episode_orders_json' => true]));
    }

    /** @return array<string, array{string, EpisodeOrder, string|null, string|null}> */
    public static function showOrders(): array
    {
        return [
            'TMDB aired'                 => ['tmdbAiring', EpisodeOrder::Aired, null, 'The Movie Database (Aired)'],
            'TheTVDB aired'              => ['tvdbAiring', EpisodeOrder::Aired, null, 'TheTVDB (Aired)'],
            'TheTVDB absolute'           => ['tvdbAbsolute', EpisodeOrder::Absolute, null, 'TheTVDB (Absolute)'],
            'a DVD order by another name' => ['tvdbDvd', EpisodeOrder::Dvd, null, 'TheTVDB (Streaming)'],
            'a named order ending in Airing' => ['tvdbUsAiring', EpisodeOrder::Alternate, null, 'TheTVDB (US Airing)'],
            'a name with a colon'        => ['tvdbNetflix', EpisodeOrder::Alternate, null, 'TheTVDB (Netflix: Part 1)'],
            'a TMDB group'               => ['tmdbGroup-0123456789abcdef01234567', EpisodeOrder::Alternate, '0123456789abcdef01234567', 'The Movie Database (Seasons)'],
            'a show never refreshed'     => ['aired', EpisodeOrder::Aired, null, null],
            'a value Plex does not list' => ['nonsense', EpisodeOrder::Alternate, null, null],
        ];
    }

    /** An empty value follows the library, which is an answer, where an item with no preferences gives none. */
    public function testAShowOnTheLibrarysOrderAnswersNoneAndAnItemWithoutPreferencesKeepsTheStoredOne(): void
    {
        $followsLibrary = PlexItemMapper::titleData(['ratingKey' => 7, 'type' => 'show'] + self::showWithOrder('', ':Library default'), '6');
        self::assertFalse($followsLibrary['keeps_episode_order'] ?? null);
        self::assertNull($followsLibrary['episode_order'] ?? null);
        self::assertNull($followsLibrary['remote_episode_order'] ?? null);

        $listed = PlexItemMapper::titleData(['ratingKey' => 7, 'type' => 'show', 'showOrdering' => 'tvdbAbsolute'], '6');
        self::assertTrue($listed['keeps_episode_order'] ?? null, 'The item attribute can be stale, so it is never read.');
        self::assertNull($listed['episode_order'] ?? null);
        self::assertNull(PlexItemMapper::episodeOrder(['showOrdering' => 'tvdbAbsolute']));
    }

    /** Each order a show offers is kept with the TMDB order it stands for, whether or not the show sets one. */
    public function testTheOrdersAShowOffersAreKept(): void
    {
        $choices = ':Library default|tmdbAiring:The Movie Database (Aired)|tmdbGroup-5f2a: The Movie Database: Story |tvdbAiring:TheTVDB (Aired)';
        foreach (['', 'tmdbGroup-5f2a'] as $set) {
            $order = PlexItemMapper::episodeOrder(self::showWithOrder($set, $choices));
            self::assertSame([
                ['id' => 'tmdbAiring', 'name' => 'The Movie Database (Aired)', 'tmdb' => 'aired'],
                ['id' => 'tmdbGroup-5f2a', 'name' => 'The Movie Database: Story', 'tmdb' => '5f2a'],
                ['id' => 'tvdbAiring', 'name' => 'TheTVDB (Aired)', 'tmdb' => ''],
            ], json_decode((string) ($order['remote_episode_orders_json'] ?? ''), true));
            self::assertSame($set === '' ? null : $set, $order['remote_episode_order'] ?? null);
        }
    }

    /** @return array<string, mixed> */
    private static function showWithOrder(string $id, string $choices): array
    {
        return ['Preferences' => ['Setting' => [
            ['id' => 'episodeSort', 'value' => '-1', 'enumValues' => '-1:Library default|0:Oldest first'],
            ['id' => 'showOrdering', 'value' => $id, 'enumValues' => $choices],
        ]]];
    }
}
