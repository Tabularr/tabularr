<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use Tests\Support\TitleTagStateDatabaseTest;

/**
 * The read rule of docs/TITLE_TAG_SYNC.md "A read", one test for each line of its table, read
 * from Plex with tag 1 linked Both Ways to Plex, Jellyfin, and Emby.
 */
final class TitleTagReadRuleTest extends TitleTagStateDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->tag(1);
        // Title 10 carries tag 1, and every server held it at its last read.
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            $this->holds($connection, 10, [1]);
            $this->read($connection);
        }
        $this->addHere(10, 1);
    }

    public function testAReadThatDidNotCoverTheLibraryChangesNothing(): void
    {
        // The read failed, so the reader names no title, and the satellite still says what it said.
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX, []);

        self::assertSame([1], $this->on(10));
        self::assertSame(1, $this->confirmed(self::PLEX, 10, 1));
    }

    public function testAnItemMissingFromAnAnswerThatListedItsLibraryChangesNoTagAndKeepsItsRecord(): void
    {
        $this->exec('DELETE FROM mediaserver_titles WHERE connection_id = ' . self::PLEX . ' AND media_title_id = 10');
        $this->read(self::PLEX, [10]);

        self::assertSame([1], $this->on(10));
        self::assertSame(1, $this->confirmed(self::PLEX, 10, 1));
        self::assertCount(1, $this->rows('SELECT 1 FROM tag_connection_items WHERE connection_id = ' . self::PLEX . ' AND media_title_id = 10'));
    }

    /**
     * A movie in two Plex library sections, whose label only the item of one section holds. That
     * item leaves its section's answer, so the read still answers the other item, which never held
     * the label: the item that left takes no tag with it.
     */
    public function testAnItemMissingFromItsSectionTakesNoTagWhenTheTitleHasAnotherItem(): void
    {
        $this->holds(self::PLEX, 10, [], '5010', section: '2');
        $this->read(self::PLEX, [10]);
        self::assertSame(2, $this->confirmed(self::PLEX, 10, 1), 'one of the two items holds the label');

        $this->exec("DELETE FROM mediaserver_titles WHERE connection_id = " . self::PLEX . " AND remote_id = '1010'");
        $this->read(self::PLEX, [10]);

        self::assertSame([1], $this->on(10), 'the item that left its section removed nothing');
        self::assertSame([null, null], $this->owed(self::JELLYFIN, 10, 1));
        self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 10, 1), 'the item that stayed is sent the title state');
    }

    public function testAnItemMadeAgainIsRecordedWithNoChangeAndIsSentTheTitlesState(): void
    {
        // Plex gave the movie a new rating key and dropped its label.
        $this->exec('DELETE FROM mediaserver_titles WHERE connection_id = ' . self::PLEX . ' AND media_title_id = 10');
        $this->holds(self::PLEX, 10, [], '9999');
        $this->read(self::PLEX, [10]);

        self::assertSame([1], $this->on(10), 'a made-again item removes nothing');
        self::assertSame(0, $this->confirmed(self::PLEX, 10, 1));
        self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 10, 1), 'the new item is sent the title state');
        self::assertSame([null, null], $this->owed(self::JELLYFIN, 10, 1));
    }

    public function testTheFirstReadAfterTheUpdateRecordsWhatTheConnectionHoldsAndChangesNoTitle(): void
    {
        // As the update leaves it: the title's tag is on, and Plex's item is unread.
        $this->title(20);
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (20, 1, 'connection', '1', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, labels_json, created_at, updated_at)
            VALUES (20, 1, 'plex', '1', 'movie', '1020', '[]', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (1, 20, '1020', NULL)");

        $this->read(self::PLEX, null, false);
        self::assertSame([], $this->rows('SELECT 1 FROM tag_mapping_titles WHERE media_title_id = 20'), 'a read of the satellite alone skips an unread item');
        $this->read(self::PLEX);

        self::assertSame([1], $this->on(20));
        self::assertSame(0, $this->confirmed(self::PLEX, 20, 1), 'the read recorded that Plex lacks it');
        self::assertNotNull($this->rows('SELECT tags_read_at FROM tag_connection_items WHERE media_title_id = 20')[0]['tags_read_at']);
        self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 20, 1), 'after its first read the connection is compared');
    }

    /**
     * The first read of an item after the update changes no title, also for a tag the item holds
     * that the update gave no record because no read before the update saw it there, such as a
     * label added in Plex after its last sync before the update. The first sync after the update
     * sends the state here to the connection, so the label is owed a removal.
     */
    public function testTheFirstReadAfterTheUpdateTakesNoTagAnItemGotSinceItsLastReadBeforeIt(): void
    {
        $this->title(30);
        $this->holds(self::PLEX, 30, [1]);
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (" . self::PLEX . ", 30, '" . self::PLEX . "030', NULL)");

        $this->read(self::PLEX, [30]);

        self::assertSame([], $this->on(30), 'the first read after the update changes no title');
        self::assertSame(1, $this->confirmed(self::PLEX, 30, 1));
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 30, 1), 'the state here is sent');
    }

    /**
     * A link made after the update reads as a new link when it is made, from the satellite, also
     * for an item no read answered since the update: a tag the item holds is an addition made in
     * that connection, and the item stays unread for its first read.
     */
    public function testALinkMadeAfterTheUpdateTakesTheTagOfAnItemStillUnread(): void
    {
        $this->title(31);
        $this->holds(self::PLEX, 31, [1]);
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (" . self::PLEX . ", 31, '" . self::PLEX . "031', NULL)");
        $link = \App\Core\Utils\RowCast::int($this->rows('SELECT id FROM tag_mappings WHERE connection_id = ' . self::PLEX . ' AND tag_id = 1')[0]['id'] ?? null);

        self::assertSucceeded($this->reads->record(self::PLEX, [31], false, [$link]));

        self::assertSame([1], $this->on(31), 'the new link brings the tag the item holds');
        self::assertSame([['tags_read_at' => null]], $this->rows('SELECT tags_read_at FROM tag_connection_items WHERE media_title_id = 31'));
        $this->read(self::PLEX, [31]);
        self::assertSame([1], $this->on(31));
    }

    /**
     * A media server's sync reads an item again only when it changed there, so most items stay
     * unread long after the update. A change made here still reaches them: until an item is read,
     * the comparison takes what its last read before the update stored, which the first read
     * would record, and a read of it stays no change.
     */
    public function testAChangeHereReachesAServerWhoseItemsNoReadAnsweredSinceTheUpdate(): void
    {
        $this->title(20);
        $this->tag(2);
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (20, 1, 'connection', '1', '2026-01-01')");
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            $this->holds($connection, 20, [1]);
            $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
                VALUES ({$connection}, 20, '{$connection}020', NULL)");
            $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed)
                SELECT id, 20, NULL FROM tag_mappings WHERE connection_id = {$connection} AND tag_id = 1");
        }

        $this->removeHere(20, 1);
        $this->addHere(20, 2);

        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            self::assertSame(['remove', 'waiting'], $this->owed($connection, 20, 1), 'the removal here reaches a server no read answered');
            self::assertSame(['add', 'waiting'], $this->owed($connection, 20, 2), 'so does an addition');
        }

        // The servers still hold tag 1 when the first read comes: it records that and changes nothing.
        $this->read(self::PLEX, [20]);
        self::assertSame([2], $this->on(20));
    }

    public function testATagTheItemOfATitleNewToTheConnectionHoldsIsAnAdditionAndNothingHeldIsNoRemoval(): void
    {
        $this->tag(2);
        $this->holds(self::PLEX, 30, [1]);
        $this->read(self::PLEX, [30]);
        self::assertSame([1], $this->on(30));

        $this->holds(self::PLEX, 31, []);
        $this->addHere(31, 2);
        $this->read(self::PLEX, [31]);
        self::assertSame([2], $this->on(31), 'nothing held by a new item removes nothing');
    }

    /**
     * The first line of the table: an answer whose items hold what a send asked for confirms the
     * send, even for an item no read answered before, as Unlink and Clear sends to items the
     * update left unread.
     */
    public function testASendToAnItemNoReadAnsweredBeforeIsConfirmedByItsAnswer(): void
    {
        $this->tag(3, [self::SONARR]);
        $this->holds(self::SONARR, 40, [3]);
        self::assertSucceeded($this->sends->oweRemovals(403, [40]));
        self::assertSame(['remove', 'waiting'], $this->owed(self::SONARR, 40, 3));

        $this->holds(self::SONARR, 40, []);
        $this->read(self::SONARR, [40]);

        self::assertSame([null, null], $this->owed(self::SONARR, 40, 3), 'the answer confirmed the removal');
        self::assertSame(0, $this->confirmed(self::SONARR, 40, 3));
        self::assertSame([], $this->on(40), 'a confirmed send is no change of the connection');
    }

    public function testASendThatWaitsIsConfirmedWhenTheItemHoldsItAndIsNoChangeOtherwise(): void
    {
        $this->removeHere(10, 1);
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));

        // Plex still holds it: the removal waits, and the read is no change.
        $this->read(self::PLEX);
        self::assertSame([], $this->on(10));
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));

        // Sent and lost: a fresh read that still finds the label counts the attempt and sends again.
        $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = 1 WHERE mapping_id = 101 AND media_title_id = 10");
        $this->read(self::PLEX);
        self::assertSame([], $this->on(10), 'a lost send is never read as an addition');
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));

        // Delivered: the read confirms it.
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);
        self::assertSame([null, null], $this->owed(self::PLEX, 10, 1));
        self::assertSame(0, $this->confirmed(self::PLEX, 10, 1));
    }

    public function testATagTheItemHoldsThatItDidNotHoldAtItsLastReadIsAnAddition(): void
    {
        $this->tag(2);
        $this->holds(self::PLEX, 10, [1, 2]);
        $this->read(self::PLEX);

        self::assertSame([1, 2], $this->on(10));
        self::assertSame('connection', $this->rows('SELECT source_kind FROM media_title_tags WHERE media_title_id = 10 AND tag_id = 2')[0]['source_kind']);
        self::assertSame(['add', 'waiting'], $this->owed(self::JELLYFIN, 10, 2));
    }

    public function testATagTheItemLacksThatItHeldAtItsLastReadIsARemoval(): void
    {
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);

        self::assertSame([], $this->on(10));
        self::assertSame(['remove', 'waiting'], $this->owed(self::JELLYFIN, 10, 1));
        self::assertSame(['remove', 'waiting'], $this->owed(self::EMBY, 10, 1));
        self::assertSame([null, null], $this->owed(self::PLEX, 10, 1));
        self::assertSame('removed', $this->rows('SELECT change_kind FROM runtime.title_tag_changes WHERE media_title_id = 10 ORDER BY id DESC LIMIT 1')[0]['change_kind']);
    }
}
