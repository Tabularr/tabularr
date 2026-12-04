<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Per-service subgroups are offered only for services that have a USABLE connection.
 *
 * "Usable" is `Connection::isUsable()`, resolved through `ProviderAvailability`. This
 * class asks that question rather than answering it, so the cases below are about group
 * KEYS; the rule itself is pinned in `Tests\Unit\Config\Registry\ProviderAvailabilityTest`.
 */
final class MediaServerGroupVisibilityTest extends TestCase
{
    /** Public group queries preserve configured services and tolerate absent group keys. */
    public function testPublicQueriesAndMissingGroupKeys(): void
    {
        $visibility = $this->visibility(['jellyfin']);
        self::assertSame([MediaServerService::from('jellyfin')], $visibility->connectedServices());
        self::assertSame('Jellyfin', MediaServerGroupVisibility::requiredConnectionLabel('jellyfin_title'));
        self::assertSame('Media Manager', MediaServerGroupVisibility::requiredConnectionLabel('mediamanager_file'));
        self::assertNull(MediaServerGroupVisibility::requiredConnectionLabel('file'));
        self::assertSame([['label' => 'Unknown', 'available' => true], ['group' => 7, 'available' => true]], $visibility->annotateGroupList([['label' => 'Unknown'], ['group' => 7]], 'group'));
    }

    /** @param list<string> $connectedTypes */
    private function visibility(array $connectedTypes): MediaServerGroupVisibility
    {
        return new MediaServerGroupVisibility(
            StubConnectionRegistry::withTypes(...$connectedTypes)->providers(),
        );
    }

    /**
     * With a Plex-only config the builders show Plex's four groups, and no Jellyfin or Emby group leaks in.
     */
    public function testPlexOnlyConfigShowsOnlyPlexGroups(): void
    {
        $visibility = $this->visibility(['plex']);

        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $visible = $visibility->isGroupVisible($group['key']);
            $expected = $group['service'] === MediaServerService::from('plex');
            self::assertSame($expected, $visible, "{$group['key']} visibility");
        }
    }

    /**
     * A media manager's Season / Disc and Episode / Track groups need one whose library has
     * seasons or discs, so Radarr alone keeps them out while it brings the Title and File groups.
     */
    public function testTheSeasonAndEpisodeGroupsNeedSonarrOrLidarr(): void
    {
        foreach (['' => false, 'radarr' => false, 'sonarr' => true, 'lidarr' => true] as $type => $shown) {
            $visibility = $this->visibility($type === '' ? [] : [$type]);
            self::assertSame($type !== '', $visibility->isGroupVisible('mediamanager_title'), "{$type} title");
            self::assertSame($type !== '', $visibility->isGroupVisible('mediamanager_file'), "{$type} file");
            self::assertSame($shown, $visibility->isGroupVisible('mediamanager_volume'), "{$type} volume");
            self::assertSame($shown, $visibility->isGroupVisible('mediamanager_entry'), "{$type} entry");
        }
        self::assertSame('Sonarr or Lidarr', MediaServerGroupVisibility::requiredConnectionLabel('mediamanager_volume'));
        self::assertSame('Sonarr or Lidarr', MediaServerGroupVisibility::requiredConnectionLabel('mediamanager_entry'));
        self::assertSame('Media Manager', MediaServerGroupVisibility::requiredConnectionLabel('mediamanager_title'));
        self::assertSame('Sonarr or Lidarr is not connected', MediaServerGroupVisibility::missingGroupSentence('mediamanager_volume'));
    }

    public function testEachServiceSeesOnlyItsOwnSubgroups(): void
    {
        $visibility = $this->visibility(['jellyfin']);

        self::assertTrue($visibility->isGroupVisible('jellyfin_title'));
        self::assertFalse($visibility->isGroupVisible('plex_title'));
        self::assertFalse($visibility->isGroupVisible('emby_file'));
    }

    /** With no media server at all, none of the twelve groups is offered. */
    public function testNoConnectionHidesEveryMediaServerGroup(): void
    {
        $visibility = $this->visibility([]);

        foreach (MediaServerColumnGroups::allGroups() as $group) {
            self::assertFalse($visibility->isGroupVisible($group['key']), "{$group['key']} must be hidden");
        }
    }

    /**
     * A provider's Details group needs a usable connection of its type that keeps Detailed, so a
     * Standard connection grays it out with the sentence that names the setting, and the other
     * provider's Details group stays grayed by its own connection's choice.
     */
    public function testADetailsGroupNeedsAConnectionThatKeepsDetailed(): void
    {
        $detailed = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed);
        $standard = new Connection('tvdb', 'TVDB', 'thetvdb', true, '', 443, true, '', 'key', '');
        $visibility = new MediaServerGroupVisibility(StubConnectionRegistry::of([$detailed, $standard])->providers());

        self::assertTrue($visibility->isGroupVisible('themoviedb_details'));
        self::assertTrue($visibility->isGroupVisible('thetvdb_title'));
        self::assertFalse($visibility->isGroupVisible('thetvdb_details'));
        self::assertFalse($this->visibility([])->isGroupVisible('themoviedb_details'));
        $disabled = new Connection('tmdb', 'TMDB', 'themoviedb', false, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed);
        self::assertFalse((new MediaServerGroupVisibility(StubConnectionRegistry::of([$disabled])->providers()))->isGroupVisible('themoviedb_details'));

        [$group] = $visibility->annotateGroupList([['group' => 'thetvdb_details']], 'group');
        self::assertFalse($group['available']);
        self::assertSame('TVDB', $group['required_connection']);
        self::assertSame('Set Details to Keep to Detailed in the settings of a TVDB connection to use this source.', $group['unavailable_title']);
        self::assertSame('Details to Keep is set to Detailed in the settings of a TVDB connection', $group['unavailable_until']);
        [$title] = $visibility->annotateGroupList([['group' => 'thetvdb_title']], 'group');
        self::assertArrayNotHasKey('unavailable_title', $title);
        self::assertSame('No TMDB connection keeps Detailed details', MediaServerGroupVisibility::missingGroupSentence('themoviedb_details'));
        self::assertSame('TMDB is not connected', MediaServerGroupVisibility::missingGroupSentence('themoviedb_title'));
    }

    public function testServarrGroupsRequireAnyEnabledServarrConnection(): void
    {
        self::assertFalse($this->visibility([])->isGroupVisible('mediamanager_title'));
        self::assertTrue($this->visibility(['sonarr'])->isGroupVisible('mediamanager_title'));
        self::assertTrue($this->visibility(['radarr'])->isGroupVisible('mediamanager_file'));
        self::assertTrue($this->visibility(['lidarr'])->isGroupVisible('mediamanager_title'));
    }

    /** Hiding is scoped to external-provider groups; nothing else may be affected. */
    public function testNonProviderGroupsAreNeverHidden(): void
    {
        $visibility = $this->visibility([]);

        foreach (['file', 'title', 'volume', 'entry', 'general', 'video', 'audio', 'text', 'music', 'people', 'calc_title'] as $group) {
            self::assertTrue($visibility->isGroupVisible($group), "$group must never be hidden");
        }
    }

    public function testAnnotatedGroupsKeepUnavailableSourcesWithConnectionNames(): void
    {
        $groups = [
            ['key' => 'file'],
            ['key' => 'plex_title'],
            ['key' => 'mediamanager_file'],
        ];

        self::assertSame(
            [
                ['key' => 'file', 'available' => true],
                ['key' => 'plex_title', 'available' => false, 'required_connection' => 'Plex'],
                ['key' => 'mediamanager_file', 'available' => false, 'required_connection' => 'Media Manager'],
            ],
            $this->visibility([])->annotateGroupList($groups, 'key'),
        );
    }
}
