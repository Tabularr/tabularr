<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Library\Merge\MetadataSourceCounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Library/Merge/MetadataSourceCounts.php
 *
 * The sources a person reads for a title are its stored keys with each media manager's upstream
 * right after its manager, which the band's Metadata line, the Media Table's column, its filter,
 * and the file name templates all show.
 */
#[CoversClass(MetadataSourceCounts::class)]
final class MetadataSourceCountsTest extends TestCase
{
    /** A manager's upstream that the title does not store follows the manager. */
    public function testAManagersUpstreamFollowsIt(): void
    {
        self::assertSame(['sonarr', 'thetvdb', 'plex'], MetadataSourceCounts::shownKeys(['sonarr', 'plex']));
        self::assertSame(['radarr', 'themoviedb', 'plex'], MetadataSourceCounts::shownKeys(['radarr', 'plex']));
        self::assertSame(['lidarr', 'musicbrainz', 'mediainfo'], MetadataSourceCounts::shownKeys(['lidarr', 'mediainfo']));
    }

    /** Stored sources that already name the upstream do not change. */
    public function testAnUpstreamTheTitleStoresKeepsItsPlace(): void
    {
        self::assertSame(['plex', 'radarr', 'nfo', 'themoviedb'], MetadataSourceCounts::shownKeys(['plex', 'radarr', 'nfo', 'themoviedb']));
        self::assertSame(['thetvdb', 'sonarr'], MetadataSourceCounts::shownKeys(['thetvdb', 'sonarr']));
    }

    /** A media server, the NFO files, and the file tags name no upstream. */
    public function testOtherSourcesNameNoUpstream(): void
    {
        self::assertSame(['plex', 'jellyfin', 'nfo', 'mediainfo'], MetadataSourceCounts::shownKeys(['plex', 'jellyfin', 'nfo', 'mediainfo']));
        self::assertSame([], MetadataSourceCounts::shownKeys([]));
    }

    /** A filter on an upstream also finds the titles that name it only through their manager. */
    public function testAnUpstreamIsStoredUnderItselfOrItsManager(): void
    {
        self::assertSame(['thetvdb', 'sonarr'], MetadataSourceCounts::storedKeysShowing(['thetvdb']));
        self::assertSame(['musicbrainz', 'lidarr', 'plex'], MetadataSourceCounts::storedKeysShowing(['musicbrainz', 'plex']));
        self::assertSame(['radarr'], MetadataSourceCounts::storedKeysShowing(['radarr']));
    }

    /** The filter's values offer MusicBrainz, the source of Lidarr's details, right after Lidarr. */
    public function testTheNamesOfferMusicBrainzAfterLidarr(): void
    {
        $names = MetadataSourceCounts::names();
        $keys = array_keys($names);

        self::assertSame('MusicBrainz', $names['musicbrainz'] ?? null);
        self::assertSame(array_search('lidarr', $keys, true) + 1, array_search('musicbrainz', $keys, true));
        self::assertSame('TheTVDB', $names['thetvdb'] ?? null);
    }
}
