<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use PHPUnit\Framework\TestCase;

/**
 * The metadata sources are `servarr`, one per media server type in catalog order, and
 * `mediainfo`. Their values are the strings `metadata.source_precedence` stores, and the media
 * server rows read their label from the descriptor.
 */
final class MetadataSourceTest extends TestCase
{
    /** The stored strings, which a stored precedence list names, so no migration is needed. */
    public function testTheCasesAreTodaysStoredValuesInShippedOrder(): void
    {
        self::assertSame(['servarr', 'nfo', 'plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb', 'mediainfo'], MetadataSource::toValues(MetadataSource::cases()));
    }

    public function testEveryMediaServerAndMetadataProviderTypeIsASourceBetweenServarrAndMediaInfo(): void
    {
        self::assertSame(
            [MetadataSource::SERVARR, MetadataSource::NFO, ...ConnectionRole::MediaServer->types(), ...ConnectionRole::MetadataProvider->types(), MetadataSource::MEDIAINFO],
            MetadataSource::toValues(MetadataSource::cases()),
        );
    }

    public function testInstancesAreInterned(): void
    {
        self::assertSame(MetadataSource::from('plex'), MetadataSource::tryFrom('plex'));
        self::assertSame(MetadataSource::cases()[0], MetadataSource::from('servarr'));
    }

    /** A media manager type, a processing type and an unknown string name no source. */
    public function testAStringThatNamesNoSourceIsRefused(): void
    {
        foreach (['sonarr', 'tdarr', 'mediaserver', '', 'Plex'] as $value) {
            self::assertNull(MetadataSource::tryFrom($value), $value);
        }

        $this->expectException(\ValueError::class);
        MetadataSource::from('sonarr');
    }

    /** The priority list shows these words, so they stay as they were. */
    public function testTheLabelsAndDescriptionsOfTodaysSources(): void
    {
        $rows = array_map(
            static fn(MetadataSource $source): array => [$source->value, $source->label(), $source->description()],
            MetadataSource::cases(),
        );

        self::assertSame([
            ['servarr', 'Sonarr, Radarr, Lidarr', 'Release dates, status, certification, genres, studio, ratings, original titles, summaries, and external IDs come from Sonarr, Radarr, and Lidarr.'],
            ['nfo', 'NFO Files', 'Titles, summaries, dates, genres, ratings, people, and external IDs come from the NFO files beside the videos and in title folders. A file Tabularr wrote gives none.'],
            ['plex', 'Plex', 'Titles, release dates, content ratings, genres, studio, original titles, taglines, collections, and summaries come from Plex. It is the only server with Rotten Tomatoes audience scores.'],
            ['jellyfin', 'Jellyfin', 'Titles, release dates, content ratings, genres, studio, original titles, taglines, and summaries come from Jellyfin.'],
            ['emby', 'Emby', 'Titles, release dates, content ratings, genres, studio, original titles, taglines, and summaries come from Emby.'],
            ['thetvdb', 'TVDB', 'Episode names, summaries, air dates, and runtimes in the order Sonarr numbers the files come from TVDB, with original language, original title, country, release dates, certification, genres, and network, found by the IDs the other sources hold or by a search.'],
            ['themoviedb', 'TMDB', 'Original language, original titles, summaries, taglines, collections, countries, release dates, certification, genres, and ratings come from TMDB, found by the IDs the other sources hold or by a search. Its posters, backdrops, and cast fill a title no other source has them for.'],
            ['mediainfo', 'MediaInfo', 'Tags come from the files themselves. MediaInfo gives MusicBrainz release IDs and provides the most accurate track durations.'],
        ], $rows);
    }

    public function testAMediaServerReadsItsLabelFromItsDescriptor(): void
    {
        foreach (ConnectionRole::MediaServer->types() as $type) {
            self::assertSame(ConnectionTypes::find($type)?->label, MetadataSource::from($type)->label(), $type);
        }
    }

    /** The list leaves out a source with no usable connection and keeps the one that needs none. */
    public function testTheListedSourcesHaveAConnectionOrNeedNone(): void
    {
        $order = MetadataSource::fromValues(['plex', 'servarr', 'mediainfo', 'themoviedb']);

        self::assertSame(
            ['servarr', 'mediainfo', 'themoviedb'],
            MetadataSource::toValues(MetadataSource::listed($order, ['servarr' => 2, 'plex' => 0, 'themoviedb' => 1])),
        );
        self::assertSame(['mediainfo'], MetadataSource::toValues(MetadataSource::listed($order, [])));
    }

    /** NFO files are listed once a library path reads them, and their line says how many do. */
    public function testNfoFilesAreListedOnceALibraryPathReadsThem(): void
    {
        self::assertSame(['mediainfo'], MetadataSource::toValues(MetadataSource::listed(MetadataSource::cases(), ['nfo' => 0])));
        self::assertSame(['nfo', 'mediainfo'], MetadataSource::toValues(MetadataSource::listed(MetadataSource::cases(), ['nfo' => 2])));
        self::assertStringContainsString('under 2 of 5 library paths.', MetadataSource::from('nfo')->descriptionFor(2, 5));
        self::assertStringContainsString('under 1 of 1 library path.', MetadataSource::from('nfo')->descriptionFor(1, 1));
        self::assertSame(MetadataSource::from('plex')->description(), MetadataSource::from('plex')->descriptionFor(2, 5));
    }

    public function testEachSourceNamesTheConnectionTypesThatFeedIt(): void
    {
        self::assertSame(ConnectionRole::MediaManager->types(), MetadataSource::from('servarr')->connectionTypes());
        self::assertSame(['plex'], MetadataSource::from('plex')->connectionTypes());
        self::assertSame([], MetadataSource::from('mediainfo')->connectionTypes());
    }

    public function testFromValuesDropsUnknownValuesAndDuplicates(): void
    {
        self::assertSame(
            ['emby', 'servarr'],
            MetadataSource::toValues(MetadataSource::fromValues(['emby', 'sonarr', 'emby', 7, null, 'servarr'])),
        );
    }
}
