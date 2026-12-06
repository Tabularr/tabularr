<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\Model\MetadataSource;
use App\Library\Merge\MetadataSourceCounts;
use PHPUnit\Framework\TestCase;

/**
 * The stored sources of a title's details as the band and the Media Table name them: a media
 * manager's details are its upstream's, so the upstream follows its manager wherever the title does
 * not store it, and a filter on the upstream finds the manager's titles.
 */
final class MetadataSourceCountsTest extends TestCase
{
    public function testAManagersUpstreamFollowsItUnlessTheTitleStoresIt(): void
    {
        self::assertSame(['sonarr', 'thetvdb', 'plex'], MetadataSourceCounts::withUpstreams(['sonarr', 'plex']));
        self::assertSame(['radarr', 'themoviedb', 'plex'], MetadataSourceCounts::withUpstreams(['radarr', 'plex']));
        self::assertSame(['lidarr', 'musicbrainz', 'mediainfo'], MetadataSourceCounts::withUpstreams(['lidarr', 'mediainfo']));
        self::assertSame(['plex', 'radarr', 'themoviedb'], MetadataSourceCounts::withUpstreams(['plex', 'radarr', 'themoviedb']));
        self::assertSame(['themoviedb', 'radarr', 'plex'], MetadataSourceCounts::withUpstreams(['themoviedb', 'radarr', 'plex']));
        self::assertSame(['plex', 'nfo'], MetadataSourceCounts::withUpstreams(['plex', 'nfo']));
    }

    public function testAnUpstreamIsNamedByItsManagersToo(): void
    {
        self::assertSame(['thetvdb', 'sonarr'], MetadataSourceCounts::keysNaming('thetvdb'));
        self::assertSame(['themoviedb', 'radarr'], MetadataSourceCounts::keysNaming('themoviedb'));
        self::assertSame(['musicbrainz', 'lidarr'], MetadataSourceCounts::keysNaming('musicbrainz'));
        self::assertSame(['plex'], MetadataSourceCounts::keysNaming('plex'));
    }

    public function testEveryNameAFilterOffersHasItsName(): void
    {
        $names = MetadataSourceCounts::names();

        self::assertSame('MusicBrainz', $names['musicbrainz'] ?? null);
        self::assertSame('TheTVDB', $names['thetvdb'] ?? null);
    }

    /** A source has one name, so the band's Metadata line names it as Metadata Priority does. */
    public function testASourceOfTheFilesIsNamedAsMetadataPriorityNamesIt(): void
    {
        foreach ([MetadataSource::NFO, MetadataSource::MEDIAINFO] as $key) {
            self::assertSame(MetadataSource::from($key)->label(), MetadataSourceCounts::name($key), $key);
        }
        self::assertSame('File Tags', MetadataSourceCounts::name(MetadataSource::MEDIAINFO));
    }
}
