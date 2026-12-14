<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\TitleTagOutboundDiffer;
use Tests\Support\TitleTagStorageTest;

/**
 * Lidarr tags an artist, while Plex, Jellyfin, and Emby tag each album, so a tag linked to Lidarr
 * and to a media server stays on the albums the media server holds it on. On lab guest 1250 on
 * 2026-12-13, All Eyez on Me carried Road Trip and Better Dayz carried Vinyl in every media server,
 * Lidarr held both on 2Pac, and Sync Title Tags gave both tags to all 9 albums of 2Pac, here and
 * in every media server. A tag added in Lidarr itself still reaches every album of an artist that
 * no media server tags album by album.
 *
 * Lidarr is connection 2 and Plex connection 3. Road Trip is tag 3, linked to Lidarr's tag 7 by
 * link 10 and to Plex by link 20, and Vinyl is tag 4, linked by links 11 and 21, all Both Ways.
 * 2Pac is Lidarr's artist 5, with All Eyez on Me (100), Better Dayz (101), and Me Against the
 * World (102) in Plex, and Loyal to the Game (103), which no media server has. Supertramp is
 * artist 6, with Crime of the Century (110) and Breakfast in America (111) in Plex.
 */
final class LidarrAlbumTagsStayOnTheirAlbumTest extends TitleTagStorageTest
{
    private const array ALBUMS = [100 => '5', 101 => '5', 102 => '5', 103 => '5', 110 => '6', 111 => '6'];

    private TitleTagOutboundDiffer $differ;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DELETE FROM media_title_tags');
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'lidarr', 'Lidarr', 'lidarr'), (3, 'plex', 'Plex', 'plex')");
        foreach ([3 => 'Road Trip', 4 => 'Vinyl'] as $id => $label) {
            $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
                VALUES ({$id}, 'tag-{$id}', '{$label}', '" . strtolower($label) . "', '2026-01-01', '2026-01-01')");
        }
        foreach ([[10, 2, '7', 3], [11, 2, '8', 4], [20, 3, 'Road Trip', 3], [21, 3, 'Vinyl', 4]] as [$id, $connection, $key, $tag]) {
            $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
                VALUES ({$id}, 'bidirectional', {$connection}, '{$key}', '{$key}', {$tag}, '2026-01-01', '2026-01-01')");
        }
        foreach (self::ALBUMS as $id => $artist) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'Album {$id}', 'album {$id}', '/music/{$id}', 'album', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, artist_remote_id, tags_json, created_at, updated_at)
                VALUES ({$id}, 2, 'lidarr', '{$id}', '{$artist}', '[]', '2026-01-01', '2026-01-01')");
            if ($id !== 103) {
                $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
                    VALUES ({$id}, 3, 'plex', 'p{$id}', 'album', '[]', '2026-01-01', '2026-01-01')");
            }
        }
        $this->differ = new TitleTagOutboundDiffer($this->main, $this->logger, $this->factory, $this->owedPushes, $this->transaction);
    }

    /** 585's case: each album keeps the tag Plex holds on it, and a second and third sync change nothing. */
    public function testTwoAlbumsOfOneArtistKeepTheirOwnTags(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->plexLabels(101, ['Vinyl']);
        $this->lidarrTags('5', [7, 8]);

        foreach (['first', 'second', 'third'] as $sync) {
            $this->sync();

            self::assertSame([
                '100 Road Trip mapping:20',
                '101 Vinyl mapping:21',
            ], $this->carried(), "The {$sync} sync.");
            self::assertSame([], $this->owed(), "The {$sync} sync queues nothing, so Lidarr keeps both tags on 2Pac.");
            self::assertSame(['10 5', '11 5'], $this->splitArtists());
        }
    }

    /** A tag a person adds to an artist in Lidarr reaches every album, Plex takes it, and the albums then keep it through Plex. */
    public function testATagAddedInLidarrReachesEveryAlbumOfTheArtist(): void
    {
        $this->lidarrTags('6', [7]);

        $this->sync();

        self::assertSame(['110 Road Trip mapping:10', '111 Road Trip mapping:10'], $this->carried());
        self::assertSame(['20 110 add', '20 111 add'], $this->owed(), 'Plex is sent the tag on both albums.');

        $this->plexReceived(110);
        $this->sync();

        self::assertSame(
            ['110 Road Trip mapping:10', '110 Road Trip mapping:20', '111 Road Trip mapping:10'],
            $this->carried(),
            'While Plex waits to add the tag to one album, that album keeps it through Lidarr.',
        );
        self::assertSame([], $this->splitArtists());

        $this->plexReceived(111);
        foreach (['second', 'third'] as $sync) {
            $this->sync();

            self::assertSame(['110 Road Trip mapping:20', '111 Road Trip mapping:20'], $this->carried(), "The {$sync} sync after Plex has the tag.");
            self::assertSame([], $this->owed());
            self::assertSame(['10 6'], $this->splitArtists());
        }
    }

    /** A tag a person removes from the last album in Plex goes from the artist in Lidarr and reaches no other album. */
    public function testATagRemovedFromTheLastAlbumInPlexLeavesTheArtist(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();
        $this->plexLabels(100, []);

        foreach (['first', 'second'] as $sync) {
            $this->sync(withDiffer: false);

            self::assertSame([], $this->carried(), "The {$sync} pull gives the tag to no album of 2Pac.");
        }
        $this->sync();

        self::assertSame(['10 100 remove', '10 101 remove', '10 102 remove', '10 103 remove'], $this->owed(), 'Lidarr is sent the removal from 2Pac.');

        $this->lidarrTags('5', []);
        $this->exec('DELETE FROM tag_owed_pushes');
        $this->sync();

        self::assertSame([], $this->splitArtists(), 'Once Lidarr no longer carries the tag, a tag added there reaches every album again.');
        self::assertSame([], $this->owed());
    }

    /** A tag removed from one album in Plex leaves that album alone, and Lidarr keeps it on the artist for the others. */
    public function testATagRemovedFromOneAlbumInPlexLeavesTheOtherAlbums(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->plexLabels(101, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();
        $this->plexLabels(101, []);

        $this->sync();

        self::assertSame(['100 Road Trip mapping:20'], $this->carried());
        self::assertSame([], $this->owed());
    }

    /** A tag removed from the artist in Lidarr comes back while an album carries it in Plex, as a removal in one app does while another holds the tag. */
    public function testATagRemovedInLidarrComesBackWhilePlexHoldsItOnAnAlbum(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();
        $this->lidarrTags('5', []);

        $this->sync();

        self::assertSame(['100 Road Trip mapping:20'], $this->carried());
        self::assertSame([], $this->splitArtists());
        self::assertSame(['10 100 add'], $this->owed(), 'Lidarr is sent the tag again for All Eyez on Me.');
    }

    /** A tag with no media server link is Lidarr's alone, so every album of the artist carries it, the one no media server has included. */
    public function testATagLinkedOnlyToLidarrReachesEveryAlbum(): void
    {
        $this->exec('DELETE FROM tag_mappings WHERE id IN (20, 21)');
        $this->lidarrTags('5', [7]);

        $this->sync();

        self::assertSame([
            '100 Road Trip mapping:10',
            '101 Road Trip mapping:10',
            '102 Road Trip mapping:10',
            '103 Road Trip mapping:10',
        ], $this->carried());
        self::assertSame([], $this->owed());
    }

    /** A pull of a scan's titles remembers the artist from a title the scan touched, and the next whole pull agrees. */
    public function testAScopedPullOfOneAlbumKeepsTheTagOffIt(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (100, 3, 'integration', 'mapping:20', '2026-01-01', '2026-01-01')");
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);

        self::assertSucceeded($this->fixture->integration->syncInbound([102]));

        self::assertSame(['100 Road Trip mapping:20'], $this->carried());
        self::assertSame(['10 5'], $this->splitArtists());
    }

    /**
     * A tag a person gives one album here stays on that album when Lidarr's push to the artist
     * lands before Plex's add does, as it does while Plex does not answer: Lidarr's pull read the
     * artist's tag with no media server holding it on an album yet and gave it to every album.
     */
    public function testATagGivenToOneAlbumHereStaysOnItWhilePlexHasNotTakenIt(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (100, 3, 'manual', 'manual', '2026-01-01', '2026-01-01')");
        $this->sync();
        self::assertSame(['10 100 add', '20 100 add'], $this->owed());

        // Lidarr took its add, and Plex refused its add once.
        $this->lidarrTags('5', [7]);
        $this->exec('DELETE FROM tag_owed_pushes WHERE mapping_id = 10');
        $this->exec('UPDATE tag_owed_pushes SET attempts = 1 WHERE mapping_id = 20');

        foreach (['first', 'second'] as $sync) {
            $this->sync();

            self::assertSame(['100 Road Trip manual'], $this->carried(), "The {$sync} sync gives the tag to no other album of 2Pac.");
            self::assertSame(['20 100 add'], $this->owed(), "The {$sync} sync queues nothing for the other albums.");
        }

        $this->plexReceived(100);
        $this->sync();

        self::assertSame(['100 Road Trip manual', '100 Road Trip mapping:20'], $this->carried());
        self::assertSame([], $this->owed());
    }

    /**
     * A tag a person gives here to the album no media server has stays on that album, because Plex
     * holds the artist's other albums apart, so Lidarr's tag on the artist reaches none of them.
     */
    public function testATagGivenHereToTheAlbumNoMediaServerHasStaysOnIt(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES (103, 3, 'manual', 'manual', '2026-01-01', '2026-01-01')");
        $this->sync();
        self::assertSame(['10 103 add'], $this->owed());

        $this->lidarrTags('5', [7]);
        $this->exec('DELETE FROM tag_owed_pushes');

        foreach (['first', 'second'] as $sync) {
            $this->sync();

            self::assertSame(['103 Road Trip manual'], $this->carried(), "The {$sync} sync gives the tag to no album Plex has.");
            self::assertSame([], $this->owed(), "The {$sync} sync queues nothing.");
        }
    }

    /**
     * A tag a person adds to an artist in Lidarr stays on the album no media server has once
     * Plex holds it on the others, because nothing there holds that album apart from the artist.
     */
    public function testATagAddedInLidarrStaysOnTheAlbumNoMediaServerHas(): void
    {
        $this->lidarrTags('5', [7]);
        $this->sync();
        foreach ([100, 101, 102] as $album) {
            $this->plexReceived($album);
        }

        foreach (['second', 'third', 'fourth'] as $sync) {
            $this->sync();

            self::assertSame([
                '100 Road Trip mapping:20',
                '101 Road Trip mapping:20',
                '102 Road Trip mapping:20',
                '103 Road Trip mapping:10',
            ], $this->carried(), "The {$sync} sync.");
            self::assertSame([], $this->owed(), "The {$sync} sync queues nothing.");
        }
    }

    /**
     * Unlinking the media server's link leaves the tag on the artist in Lidarr, because Unlink takes
     * away only the link and what it pulled, and with no media server link left to hold the albums
     * apart, Lidarr's tag reaches every album of the artist, as a tag linked only to Lidarr does.
     */
    public function testUnlinkingTheMediaServerLinkLeavesLidarrsTagOnTheArtist(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();
        self::assertSame(['10 5'], $this->splitArtists());

        self::assertSucceeded($this->fixture->integration->deleteMapping(20));
        foreach (['first', 'second'] as $sync) {
            $this->sync();

            self::assertSame([], $this->owed(), "The {$sync} sync sends Lidarr no removal.");
            self::assertSame([
                '100 Road Trip mapping:10',
                '101 Road Trip mapping:10',
                '102 Road Trip mapping:10',
                '103 Road Trip mapping:10',
            ], $this->carried(), "The {$sync} sync.");
            self::assertSame([], $this->splitArtists());
        }
    }

    /**
     * A media server connection that is turned off keeps the albums it holds apart as they are, so
     * Lidarr's tag reaches no other album while it is off, nothing is queued for it, and nothing
     * changes when it is turned on again. Forgetting the artist would give every album the tag and
     * queue adds that the media server would take once it is on.
     */
    public function testAMediaServerTurnedOffKeepsTheAlbumsApart(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();

        foreach (['turned off' => 0, 'turned on again' => 1] as $state => $enabled) {
            $this->exec("UPDATE connections SET enabled = {$enabled} WHERE id = 3");
            $this->sync();

            self::assertSame(['100 Road Trip mapping:20'], $this->carried(), "Plex {$state}.");
            self::assertSame([], $this->owed(), "Plex {$state}: nothing is queued.");
            self::assertSame(['10 5'], $this->splitArtists(), "Plex {$state}.");
        }
    }

    /**
     * A tag added in Lidarr reaches the albums of a media server connection that is turned off, and
     * those albums keep it through the other owners once it is on again.
     */
    public function testATagAddedInLidarrReachesTheAlbumsOfAMediaServerTurnedOff(): void
    {
        $this->lidarrTags('6', [7]);
        $this->sync();
        $this->plexReceived(110);
        $this->plexReceived(111);
        $this->sync();
        self::assertSame(['10 6'], $this->splitArtists());

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        $this->sync();

        self::assertSame([
            '110 Road Trip mapping:10',
            '110 Road Trip mapping:20',
            '111 Road Trip mapping:10',
            '111 Road Trip mapping:20',
        ], $this->carried(), 'The tag is Lidarr\'s own, and no media server in use holds the albums apart.');
        self::assertSame([], $this->owed());
    }

    /** Unlinking the Lidarr tag forgets its artists with it. */
    public function testDeletingALinkForgetsItsArtists(): void
    {
        $this->plexLabels(100, ['Road Trip']);
        $this->lidarrTags('5', [7]);
        $this->sync();

        self::assertSucceeded($this->fixture->integration->deleteMapping(10));

        self::assertSame([], $this->splitArtists());
    }

    /** Pulls every link, as Sync Title Tags does, and compares what each link owes when `$withDiffer`. */
    private function sync(bool $withDiffer = true): void
    {
        self::assertSucceeded($this->fixture->integration->syncInbound());
        if ($withDiffer) {
            self::assertSucceeded($this->differ->enqueueDifferences());
        }
    }

    /** @param list<string> $labels */
    private function plexLabels(int $album, array $labels): void
    {
        $this->exec("UPDATE mediaserver_titles SET labels_json = '" . json_encode($labels) . "' WHERE media_title_id = {$album}");
    }

    /** @param list<int> $tags */
    private function lidarrTags(string $artist, array $tags): void
    {
        $this->exec("UPDATE mediamanager_titles SET tags_json = '" . json_encode($tags) . "' WHERE artist_remote_id = '{$artist}'");
    }

    /** Plex took the add queued for one album, as the drain and the mirror leave it. */
    private function plexReceived(int $album): void
    {
        $this->plexLabels($album, ['Road Trip']);
        $this->exec("DELETE FROM tag_owed_pushes WHERE mapping_id = 20 AND media_title_id = {$album}");
    }

    /** @return list<string> each album, tag, and owner, leaving out the series the storage fixture holds */
    private function carried(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['media_title_id'] ?? null) . ' ' . RowCast::string($row['label'] ?? null) . ' ' . RowCast::string($row['source_key'] ?? null),
            $this->rows('SELECT t.media_title_id, g.label, t.source_key FROM media_title_tags t JOIN tags g ON g.id = t.tag_id
                          WHERE t.media_title_id >= 100 ORDER BY t.media_title_id, g.label, t.source_key'),
        );
    }

    /** @return list<string> each link, album, and operation queued, leaving out the series the storage fixture holds */
    private function owed(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['mapping_id'] ?? null) . ' ' . RowCast::string($row['media_title_id'] ?? null) . ' ' . RowCast::string($row['operation'] ?? null),
            $this->rows('SELECT mapping_id, media_title_id, operation FROM tag_owed_pushes WHERE media_title_id >= 100 ORDER BY mapping_id, media_title_id'),
        );
    }

    /** @return list<string> each link and the artist it remembers */
    private function splitArtists(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['mapping_id'] ?? null) . ' ' . RowCast::string($row['artist_remote_id'] ?? null),
            $this->rows('SELECT mapping_id, artist_remote_id FROM tag_mapping_split_artists ORDER BY mapping_id, artist_remote_id'),
        );
    }
}
