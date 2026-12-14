<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagSource;
use Tests\Support\TitleTagStateDatabaseTest;

/**
 * The cases of the title tag sync redesign, section 5, at the level of the state, the link
 * records, and the sends: each test says what a person does, and what Tabularr and every
 * connection hold after the syncs that follow. The redesign's decisions of 2026-12-14 each have a
 * test named after them that fails without the rule.
 */
final class TitleTagSyncCasesTest extends TitleTagStateDatabaseTest
{
    /** Tag 1 on title 10, linked Both Ways to the three servers, each holding it at its last read. */
    private function heldByEveryServer(): void
    {
        $this->tag(1);
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            $this->holds($connection, 10, [1]);
            $this->read($connection);
        }
        self::assertSame([1], $this->on(10));
    }

    /** One sync: each connection's sends delivered, then each connection read. */
    private function round(): void
    {
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY, self::SONARR, self::RADARR, self::LIDARR] as $connection) {
            $this->deliver($connection);
            $this->read($connection);
        }
    }

    public function testATagRemovedInOneServerIsRemovedHereAndInEveryOther(): void
    {
        $this->heldByEveryServer();
        $this->holds(self::JELLYFIN, 10, []);
        $this->round();
        $this->round();

        self::assertSame([], $this->on(10));
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            self::assertSame([[(string) ($connection . '010'), [], null]], $this->itemsOf($connection, 10), 'every server lost the tag');
            self::assertSame([null, null], $this->owed($connection, 10, 1));
        }
    }

    public function testATagRemovedInEveryServerAtOnceStaysRemoved(): void
    {
        // 606 1: Plex, Jellyfin, and Emby lose the tag between two syncs.
        $this->heldByEveryServer();
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            $this->holds($connection, 10, []);
        }
        $this->round();
        $this->round();
        $this->round();

        self::assertSame([], $this->on(10));
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            self::assertSame([], $this->itemsOf($connection, 10)[0][1], 'the tag came back in a server');
        }
        self::assertSame([], $this->rows("SELECT 1 FROM tag_mapping_titles WHERE send_state IS NOT NULL"), 'nothing is owed');
    }

    public function testATagRemovedHereLeavesEveryServer(): void
    {
        $this->heldByEveryServer();
        $this->removeHere(10, 1);
        $this->round();

        self::assertSame([], $this->on(10));
        foreach ([self::PLEX, self::JELLYFIN, self::EMBY] as $connection) {
            self::assertSame([], $this->itemsOf($connection, 10)[0][1]);
        }
    }

    public function testATagAddedInOneServerIsAddedHereAndSentOn(): void
    {
        $this->heldByEveryServer();
        $this->tag(2);
        $this->holds(self::EMBY, 10, [1, 2]);
        $this->round();
        $this->round();

        self::assertSame([1, 2], $this->on(10));
        self::assertSame([1, 2], $this->itemsOf(self::PLEX, 10)[0][1]);
        self::assertSame([1, 2], $this->itemsOf(self::JELLYFIN, 10)[0][1]);
    }

    public function testALostSendIsSentAgainAndRefusedAfterItsAttemptsAndNeverReadAsARemoval(): void
    {
        // Plex answers 200 to a label edit with a wrong section type and does nothing.
        $this->heldByEveryServer();
        $this->tag(2);
        $this->addHere(10, 2);
        for ($attempt = 1; $attempt <= SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS; $attempt++) {
            self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 10, 2), 'attempt ' . $attempt);
            $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = attempts + 1, available_at = NULL
                WHERE mapping_id = 102 AND media_title_id = 10");
            $this->read(self::PLEX);
            self::assertSame([1, 2], $this->on(10), 'a send that did not land is no removal');
        }

        self::assertSame(['add', 'refused'], $this->owed(self::PLEX, 10, 2));
        $this->round();
        self::assertSame(['add', 'refused'], $this->owed(self::PLEX, 10, 2), 'a refused send is not sent again for the same state');
        self::assertSame([1, 2], $this->on(10));
    }

    /** A link turned off is neither read nor sent: a removal there changes nothing here, and one here is not sent there. */
    public function testALinkTurnedOffIsNeitherReadNorSent(): void
    {
        $this->heldByEveryServer();
        $this->tag(2);
        $this->exec('UPDATE tag_mappings SET enabled = 0 WHERE connection_id = ' . self::JELLYFIN);

        $this->holds(self::JELLYFIN, 10, []);
        $this->read(self::JELLYFIN);
        self::assertSame([1], $this->on(10), 'a removal through a link that is off changes nothing');

        $this->addHere(10, 2);
        $this->removeHere(10, 1);
        self::assertSame([null, null], $this->owed(self::JELLYFIN, 10, 1));
        self::assertSame([null, null], $this->owed(self::JELLYFIN, 10, 2));
        self::assertSame(['remove', 'waiting'], $this->owed(self::PLEX, 10, 1));
    }

    public function testAServerTurnedOffGetsWhatItLacksAndAChangeThereWhileOffIsItsChange(): void
    {
        $this->heldByEveryServer();
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::EMBY);
        $this->tag(2);
        $this->addHere(10, 2);
        // While Emby is off a person removes tag 1 there.
        $this->holds(self::EMBY, 10, []);
        $this->round();
        self::assertSame([null, null], $this->owed(self::EMBY, 10, 2), 'nothing is owed to a connection that is off');
        self::assertSame([1, 2], $this->on(10));

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = ' . self::EMBY);
        $this->round();
        $this->round();

        self::assertSame([2], $this->on(10), 'the removal made in Emby while it was off is Emby\'s change');
        self::assertSame([2], $this->itemsOf(self::EMBY, 10)[0][1], 'and Emby got the tag it lacked');
        self::assertSame([2], $this->itemsOf(self::PLEX, 10)[0][1]);
    }

    public function testDecision5APullOnlyLinkKeepsARemovalHereAndSendsNothingBack(): void
    {
        $this->tag(1, [self::PLEX], 'inbound');
        $this->holds(self::PLEX, 10, [1]);
        $this->read(self::PLEX);
        self::assertSame([1], $this->on(10));

        $this->removeHere(10, 1);
        $this->round();
        $this->round();
        self::assertSame([], $this->on(10), 'a removal here stays');
        self::assertSame([1], $this->itemsOf(self::PLEX, 10)[0][1], 'and Plex keeps the tag');

        // A later change there still comes here.
        $this->tag(2, [self::PLEX], 'inbound');
        $this->holds(self::PLEX, 10, [1, 2]);
        $this->round();
        self::assertSame([2], $this->on(10));
    }

    public function testAPushOnlyLinkGetsATagRemovedThereBack(): void
    {
        $this->tag(1, [self::PLEX], 'outbound');
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);
        $this->addHere(10, 1);
        $this->round();
        self::assertSame([1], $this->itemsOf(self::PLEX, 10)[0][1]);

        $this->holds(self::PLEX, 10, []);
        $this->round();
        $this->round();
        self::assertSame([1], $this->on(10));
        self::assertSame([1], $this->itemsOf(self::PLEX, 10)[0][1], 'sent back');
    }

    public function testDecision1WhenTwoSidesChangeOneTagBetweenTwoSyncsTheAdditionWins(): void
    {
        // Jellyfin has not received tag 1 yet: an add waits.
        $this->tag(1);
        $this->holds(self::PLEX, 10, [1]);
        $this->holds(self::EMBY, 10, [1]);
        $this->holds(self::JELLYFIN, 10, []);
        foreach ([self::PLEX, self::EMBY, self::JELLYFIN] as $connection) {
            $this->read($connection);
        }
        $this->addHere(10, 1);
        self::assertSame(['add', 'waiting'], $this->owed(self::JELLYFIN, 10, 1));
        // The tag was turned on here before each server's last read.
        $this->exec("UPDATE tag_mapping_titles SET confirmed_at = '2000-01-01 00:00:01'");
        $this->exec("UPDATE media_title_tags SET changed_at = '2000-01-01 00:00:00'");
        // A person removes it in Plex, and before the next sync a person adds it in Jellyfin.
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);
        self::assertSame([], $this->on(10));
        $this->holds(self::JELLYFIN, 10, [1]);
        $this->read(self::JELLYFIN);

        self::assertSame([1], $this->on(10), 'the addition wins');
        $this->round();
        $this->round();
        self::assertSame([1], $this->on(10));
        self::assertSame([1], $this->itemsOf(self::PLEX, 10)[0][1], 'Plex got it back');
        $conflict = $this->rows("SELECT conflict_with FROM runtime.title_tag_changes WHERE media_title_id = 10 AND source_key = '2' AND change_kind = 'added'");
        self::assertNotNull($conflict[0]['conflict_with'] ?? null, 'the history names the change the addition overrode');
    }

    public function testDecision1ARemovalReadAfterAnotherSideAddedTheTagLosesToTheAddition(): void
    {
        $this->heldByEveryServer();
        $this->removeHere(10, 1);
        $this->round();
        // Plex read last with no tag. Now a person adds it here, and before Plex's next read a
        // person there removes the label Plex has not received yet... and adds then removes it.
        $this->exec("UPDATE tag_mapping_titles SET confirmed = 1, confirmed_at = '2000-01-01' WHERE mapping_id = 101 AND media_title_id = 10");
        $this->addHere(10, 1);
        $this->exec("UPDATE tag_mapping_titles SET send_operation = NULL, send_state = NULL WHERE mapping_id = 101");
        $this->read(self::PLEX);

        self::assertSame([1], $this->on(10), 'a removal read from Plex lost to the later addition here');
        self::assertSame([['n' => 1]], $this->rows("SELECT COUNT(*) AS n FROM runtime.title_tag_changes WHERE media_title_id = 10 AND change_kind = 'removed' AND conflict_with IS NOT NULL"));
        self::assertSame(['add', 'waiting'], $this->owed(self::PLEX, 10, 1), 'Plex is sent the tag back');
    }

    public function testDecision3ARulesTagRemovedInAServerStaysRemoved(): void
    {
        $this->heldByEveryServer();
        $this->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, created_at, updated_at)
            VALUES (7, 'rule', 'Rule', 'rule', '{}', '2026-01-01', '2026-01-01')");
        $this->exec('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (7, 1)');
        $this->holds(self::PLEX, 10, []);
        $this->read(self::PLEX);

        self::assertSame([], $this->on(10));
        self::assertSame('exclusion', $this->rows('SELECT kind FROM tag_definition_titles WHERE definition_id = 7 AND media_title_id = 10')[0]['kind'] ?? null);
    }

    public function testAHiddenPairIsNeitherReadNorSent(): void
    {
        $this->heldByEveryServer();
        $this->exec("INSERT INTO tag_mapping_exclusions (mapping_id, media_title_id, created_at) VALUES (101, 10, '2026-01-01')");
        $this->holds(self::PLEX, 10, []);
        $this->round();
        self::assertSame([1], $this->on(10), 'a removal in a hidden pair is not read');

        $this->removeHere(10, 1);
        self::assertSame([null, null], $this->owed(self::PLEX, 10, 1), 'and nothing is sent to it');
    }

    public function testAHeldLinkSendsNothing(): void
    {
        $this->tag(1, [self::SONARR]);
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (4, 'sonarr', '1', 'another-name')");
        $this->holds(self::SONARR, 10, []);
        $this->read(self::SONARR);
        $this->addHere(10, 1);

        self::assertSame([null, null], $this->owed(self::SONARR, 10, 1));
    }

    public function testLidarrATagAddedToAnArtistReachesEveryAlbum(): void
    {
        $this->tag(1, [self::LIDARR, self::PLEX]);
        foreach ([40, 41, 42] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
            $this->holds(self::PLEX, $album, []);
        }
        $this->round();
        $this->artistHolds('artist-1', [1]);
        $this->round();
        $this->round();

        foreach ([40, 41, 42] as $album) {
            self::assertSame([1], $this->on($album));
            self::assertSame([1], $this->itemsOf(self::PLEX, $album)[0][1]);
        }
    }

    public function testLidarrATagGivenOneAlbumStaysOnItAndTheArtistTakesIt(): void
    {
        // 585: one album of an artist gets a tag in Plex.
        $this->tag(1, [self::LIDARR, self::PLEX, self::JELLYFIN]);
        foreach ([40, 41, 42] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
            $this->holds(self::PLEX, $album, []);
            $this->holds(self::JELLYFIN, $album, []);
        }
        $this->round();
        $this->holds(self::PLEX, 40, [1]);
        $digests = [];
        for ($round = 0; $round < 3; $round++) {
            $this->round();
            $digests[] = json_encode([$this->on(40), $this->on(41), $this->on(42), $this->itemsOf(self::LIDARR, 41), $this->rows('SELECT mapping_id, media_title_id, send_state FROM tag_mapping_titles WHERE send_state IS NOT NULL')]);
        }

        self::assertSame([1], $this->on(40));
        self::assertSame([], $this->on(41));
        self::assertSame([], $this->on(42));
        self::assertSame([1], $this->itemsOf(self::LIDARR, 41)[0][1], 'Lidarr holds it on the artist');
        self::assertSame([], $this->itemsOf(self::JELLYFIN, 41)[0][1], 'and no other album got it in a server');
        self::assertSame([1], $this->itemsOf(self::JELLYFIN, 40)[0][1]);
        self::assertSame($digests[1], $digests[2], 'the rounds settle');
    }

    public function testLidarrATagRemovedFromTheArtistWhileAServerHoldsItOnAnAlbumTurnsEveryAlbumOff(): void
    {
        $this->tag(1, [self::LIDARR, self::PLEX]);
        foreach ([40, 41] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
            $this->holds(self::PLEX, $album, []);
        }
        $this->round();
        $this->holds(self::PLEX, 40, [1]);
        $this->round();
        $this->round();
        self::assertSame([1], $this->itemsOf(self::LIDARR, 40)[0][1]);

        $this->artistHolds('artist-1', []);
        $this->round();
        $this->round();

        self::assertSame([], $this->on(40));
        self::assertSame([], $this->itemsOf(self::PLEX, 40)[0][1], 'the server was sent the removal');
        self::assertSame([], $this->itemsOf(self::LIDARR, 40)[0][1]);
    }

    public function testLidarrATagRemovedInAServerFromTheLastAlbumThatHasItLeavesTheArtist(): void
    {
        $this->tag(1, [self::LIDARR, self::PLEX]);
        foreach ([40, 41] as $album) {
            $this->holds(self::LIDARR, $album, [], 'a' . $album, 'artist-1');
            $this->holds(self::PLEX, $album, []);
        }
        $this->round();
        $this->holds(self::PLEX, 40, [1]);
        $this->round();
        $this->round();

        $this->holds(self::PLEX, 40, []);
        $this->round();
        $this->round();

        self::assertSame([], $this->on(40));
        self::assertSame([], $this->itemsOf(self::LIDARR, 40)[0][1]);
        self::assertSame([], $this->on(41));
    }

    public function testANewAlbumOfAnArtistTakesLidarrsTagOnlyWhenEveryOtherAlbumCarriesIt(): void
    {
        $this->tag(1, [self::LIDARR]);
        $this->tag(2, [self::LIDARR]);
        foreach ([40, 41] as $album) {
            $this->holds(self::LIDARR, $album, [1, 2], 'a' . $album, 'artist-1');
        }
        $this->read(self::LIDARR);
        $this->removeHere(41, 2);
        $this->exec("UPDATE tag_mapping_titles SET send_operation = NULL, send_state = NULL");
        $this->holds(self::LIDARR, 42, [1, 2], 'a42', 'artist-1');
        $this->read(self::LIDARR, [42]);

        self::assertSame([1], $this->on(42), 'tag 1 is on every other album; tag 2 is not');
    }

    public function testAChangeHereReachesEveryServerAndTheHistoryNamesIt(): void
    {
        $this->heldByEveryServer();
        self::assertSucceeded($this->changes->apply([TitleTagChange::remove(10, 1, TitleTagSource::person(3, self::PLEX))]));
        $row = $this->rows('SELECT source_kind, source_key, via_connection_id FROM title_tag_removals WHERE media_title_id = 10')[0];

        self::assertSame(['person', '3', self::PLEX], [$row['source_kind'], $row['source_key'], $row['via_connection_id']]);
        self::assertSame([['n' => 2]], $this->rows("SELECT COUNT(*) AS n FROM runtime.title_tag_changes WHERE media_title_id = 10"));
    }
}
