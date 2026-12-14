<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use Tests\Support\TitleTagStateDatabaseTest;

/**
 * Lidarr tags an artist, and Tabularr and every media server tag an album. A tag is on for the
 * artist in Lidarr while any album of the artist reached by the link has it here, and a read of
 * Lidarr changes an album only where the artist's tags changed since that album's last read, so
 * each album keeps the tags given to it alone.
 */
final class LidarrAlbumTagsTest extends TitleTagStateDatabaseTest
{
    /** Albums 40, 41, and 42 of one artist, which Lidarr and Plex both hold, read once with no tags. */
    private function threeAlbums(int ...$tagIds): void
    {
        foreach ($tagIds as $tagId) {
            $this->tag($tagId, [self::LIDARR, self::PLEX]);
        }
        foreach ([40, 41, 42] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
            $this->holds(self::PLEX, $album, []);
        }
        $this->round();
    }

    /** One sync: each connection's sends delivered, then each connection read. */
    private function round(): void
    {
        foreach ([self::PLEX, self::LIDARR] as $connection) {
            $this->deliver($connection);
            $this->read($connection);
        }
    }

    /**
     * A tag Lidarr holds on the artist is on for every album, and a person who removes it from one
     * album in Plex takes it off that album alone: the other albums keep it, and Lidarr keeps it on
     * the artist while any album is on.
     */
    public function testATagRemovedFromOneAlbumInPlexLeavesTheOtherAlbums(): void
    {
        $this->threeAlbums(1);
        $this->artistHolds('artist-1', [1]);
        for ($round = 0; $round < 2; $round++) {
            $this->round();
        }
        self::assertSame([[1], [1], [1]], [$this->on(40), $this->on(41), $this->on(42)]);

        $this->holds(self::PLEX, 40, []);
        for ($round = 0; $round < 3; $round++) {
            $this->round();
        }

        self::assertSame([[], [1], [1]], [$this->on(40), $this->on(41), $this->on(42)]);
        self::assertSame([1], $this->itemsOf(self::LIDARR, 41)[0][1], 'Lidarr keeps the tag on the artist');
        self::assertSame([[], [1], [1]], [$this->itemsOf(self::PLEX, 40)[0][1], $this->itemsOf(self::PLEX, 41)[0][1], $this->itemsOf(self::PLEX, 42)[0][1]]);
    }

    public function testTwoAlbumsOfOneArtistKeepTheirOwnTags(): void
    {
        $this->threeAlbums(1, 2);
        $this->addHere(40, 1);
        $this->addHere(41, 2);
        for ($round = 0; $round < 3; $round++) {
            $this->round();
        }

        self::assertSame([[1], [2], []], [$this->on(40), $this->on(41), $this->on(42)]);
        self::assertSame([1, 2], $this->itemsOf(self::LIDARR, 40)[0][1], 'Lidarr holds both on the artist');
        self::assertSame([[1], [2], []], [$this->itemsOf(self::PLEX, 40)[0][1], $this->itemsOf(self::PLEX, 41)[0][1], $this->itemsOf(self::PLEX, 42)[0][1]]);
    }

    public function testATagLinkedOnlyToLidarrReachesEveryAlbum(): void
    {
        $this->tag(1, [self::LIDARR]);
        foreach ([40, 41, 42] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
        }
        $this->read(self::LIDARR);
        $this->artistHolds('artist-1', [1]);
        $this->read(self::LIDARR);

        self::assertSame([[1], [1], [1]], [$this->on(40), $this->on(41), $this->on(42)]);
    }

    /** A read of one album, as a scan of its folder makes, keeps off it a tag a person took off it. */
    public function testAReadOfOneAlbumKeepsATagOffThatAPersonTookOffIt(): void
    {
        $this->tag(1, [self::LIDARR]);
        foreach ([40, 41] as $album) {
            $this->holds(self::LIDARR, $album, [1], 'a' . $album, 'artist-1');
        }
        $this->read(self::LIDARR);
        $this->removeHere(41, 1);

        $this->read(self::LIDARR, [41]);

        self::assertSame([[1], []], [$this->on(40), $this->on(41)]);
    }

    /** A tag given here to an album no media server holds stays on it, and Lidarr takes it on the artist. */
    public function testATagGivenHereToAnAlbumNoServerHoldsStaysOnIt(): void
    {
        $this->tag(1, [self::LIDARR, self::PLEX]);
        $this->holds(self::LIDARR, 40, [], 'a40', 'artist-1');
        $this->holds(self::PLEX, 40, []);
        $this->holds(self::LIDARR, 41, [], 'a41', 'artist-1');
        $this->round();
        $this->addHere(41, 1);
        for ($round = 0; $round < 3; $round++) {
            $this->round();
        }

        self::assertSame([[], [1]], [$this->on(40), $this->on(41)]);
        self::assertSame([1], $this->itemsOf(self::LIDARR, 40)[0][1]);
        self::assertSame([], $this->itemsOf(self::PLEX, 40)[0][1]);
    }

    /** Deleting a link forgets what it confirmed and owed for every album, and leaves the albums their tags (decision 4 A). */
    public function testDeletingALinkForgetsItsRecordsAndLeavesTheTags(): void
    {
        $this->threeAlbums(1);
        $this->addHere(40, 1);
        $this->round();

        $this->exec('DELETE FROM tag_mappings WHERE id = ' . (self::LIDARR * 100 + 1));

        self::assertSame([], $this->rows('SELECT * FROM tag_mapping_titles WHERE mapping_id = ' . (self::LIDARR * 100 + 1)));
        self::assertSame([1], $this->on(40));
    }

    /**
     * A removal that waits to be sent is not undone by a read made before it reaches Plex, because
     * Plex still holding the tag is what the waiting send is about to change.
     */
    public function testAReadBeforeAWaitingRemovalIsSentChangesNothing(): void
    {
        $this->tag(1, [self::PLEX]);
        $this->holds(self::PLEX, 10, [1]);
        $this->read(self::PLEX);
        $this->removeHere(10, 1);
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));

        $this->read(self::PLEX);

        self::assertSame([], $this->on(10));
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));
    }

    /** An addition that waits to be sent is not undone by a read made before it reaches Plex either. */
    public function testAReadBeforeAWaitingAdditionIsSentChangesNothing(): void
    {
        $this->tag(1, [self::PLEX]);
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);
        $this->addHere(10, 1);

        $this->read(self::PLEX);

        self::assertSame([1], $this->on(10));
        self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 10, 1));
    }
}
