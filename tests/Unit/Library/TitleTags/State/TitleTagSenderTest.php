<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagSender;
use App\Library\TitleTags\State\TitleTagSource;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\StubMediaServerPause;
use Tests\Support\TitleTagStackFactory;
use Tests\Support\TitleTagStorageTest;

/**
 * The sender over the production schema with a recording gateway: what a send writes to the app,
 * how its answer or a read-back confirms it, and what waits, fails, is refused, or is a copy's.
 *
 * The fixture is one Sonarr connection with tags 1 and 2 linked Both Ways as links 1 and 2,
 * Sonarr items 10, 11, and 12 holding tag 1 for titles 10, 11, and 12, each read since the
 * update, and link 1 owing an add on title 10.
 */
final class TitleTagSenderTest extends TitleTagStorageTest
{
    private RecordingRemoteTagGateway $gateway;
    private TitleTagSender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 10");
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
            VALUES (1, 10, '10', '2026-01-01'), (1, 11, '11', '2026-01-01'), (1, 12, '12', '2026-01-01')");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '1', 'Remote 1'), (1, 'sonarr', '2', 'Remote 2')");
        $this->gateway = new RecordingRemoteTagGateway();
        $this->gateway->holdsByItem = ['10' => [], '11' => ['1'], '12' => ['1']];
        $this->sender = $this->stackWith()->sender;
    }

    /** A send reaches Sonarr, whose answer is the item's tags, which confirms it and is the satellite's copy. */
    public function testASendReachesTheAppAndItsAnswerConfirmsIt(): void
    {
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->sender->drainAll()));

        self::assertSame([['add', '1', [10]]], $this->applied());
        self::assertSame([['confirmed' => 1, 'send_state' => null]], $this->rows('SELECT confirmed, send_state FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id = 10'));
        self::assertSame([['tags_json' => '[1]']], $this->rows('SELECT tags_json FROM mediamanager_titles WHERE media_title_id = 10'));
    }

    /** A send to a paused server waits without spending an attempt. */
    public function testASendToAPausedConnectionWaitsWithoutUsingAnAttempt(): void
    {
        $sender = $this->stackWith(pause: new StubMediaServerPause('Sonarr is paused while its library is replaced.'))->sender;

        self::assertSucceeded($sender->drainAll());

        self::assertSame([], $this->gateway->applied);
        self::assertSame([['send_state' => 'waiting', 'attempts' => 0, 'last_error' => 'Sonarr is paused while its library is replaced.']], $this->rows('SELECT send_state, attempts, last_error FROM tag_mapping_titles WHERE id = 1'));
    }

    /**
     * An add Sonarr strips at once counts an attempt and waits, and after the last attempt the pair
     * is refused, so it is not sent again until the tag changes here.
     */
    public function testAnAddTheAppStripsIsRefusedAfterItsAttempts(): void
    {
        $this->gateway->reportTagsByTitle = [10 => []];

        self::assertSucceeded($this->sender->drainAll());
        self::assertSame([['send_state' => 'waiting', 'attempts' => 1]], $this->rows('SELECT send_state, attempts FROM tag_mapping_titles WHERE id = 1'));
        for ($try = 2; $try <= SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS + 1; $try++) {
            $this->exec("UPDATE tag_mapping_titles SET available_at = '2000-01-01' WHERE id = 1");
            self::assertSucceeded($this->sender->drainAll());
        }

        self::assertCount(SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS, $this->gateway->applied);
        self::assertSame([['send_state' => 'refused']], $this->rows('SELECT send_state FROM tag_mapping_titles WHERE id = 1'));
        self::assertSame([['media_title_id' => 10]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1'), 'The tag stays on here.');
    }

    /** A removal Sonarr puts back at once counts an attempt the same way, and the tag stays off here. */
    public function testARemovalTheAppPutsBackCountsAnAttempt(): void
    {
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, 11, 1, 'remove', 'waiting', '2000-01-01')");
        $this->gateway->reportTagsByTitle = [11 => ['1']];

        self::assertSucceeded($this->sender->drainAll());

        self::assertSame([['remove', '1', [11]]], $this->applied());
        self::assertSame([['send_state' => 'waiting', 'attempts' => 1]], $this->rows('SELECT send_state, attempts FROM tag_mapping_titles WHERE mapping_id = 1 AND media_title_id = 11'));
        self::assertSame([], $this->rows('SELECT * FROM media_title_tags WHERE media_title_id = 11'));
    }

    /** A link whose tag Sonarr names differently now is held, so its sends wait without an attempt. */
    public function testALinkWhoseAppNameChangedSendsNothing(): void
    {
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE remote_tag_id = '1'");

        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 1], self::assertSucceeded($this->sender->drainAll()));

        self::assertSame([], $this->gateway->applied);
        self::assertSame([['send_state' => 'waiting', 'attempts' => 0]], $this->rows('SELECT send_state, attempts FROM tag_mapping_titles WHERE id = 1'));
    }

    /** A link whose tag number left Sonarr's catalog is held too. */
    public function testALinkWhoseTagNumberLeftTheCatalogSendsNothing(): void
    {
        $this->exec("DELETE FROM mediamanager_tags WHERE remote_tag_id = '1'");

        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 1], self::assertSucceeded($this->sender->drainAll()));
        self::assertSame([], $this->gateway->applied);
    }

    /** A link made by name finds Sonarr's tag by that name on its first send and keeps the number. */
    public function testTheFirstSendStoresTheTagNumberSonarrAnswers(): void
    {
        $this->exec("UPDATE tag_mappings SET remote_key = 'name:new-tag', remote_name = 'new-tag' WHERE id = 1");
        $this->gateway->keysByLabel = ['new-tag' => '9'];
        $this->gateway->holdsByItem = ['10' => [], '11' => [], '12' => []];

        self::assertSucceeded($this->sender->drainAll());

        self::assertSame([['', 'new-tag']], $this->gateway->ensured);
        self::assertSame([['remote_key' => '9']], $this->rows('SELECT remote_key FROM tag_mappings WHERE id = 1'));
        self::assertSame([['add', '9', [10]]], $this->applied());
    }

    /** A partial refusal confirms what landed and keeps the rest waiting with an attempt spent. */
    public function testAPartialRefusalConfirmsWhatLandedAndKeepsTheRest(): void
    {
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (11, 2, 'person', '', '2026-01-01')");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at)
            VALUES (1, 12, 1, 'remove', 'waiting', '2000-01-01'), (2, 11, 0, 'add', 'waiting', '2000-01-01')");
        $this->gateway->refuseTitleIds = [12];

        self::assertSame(['sent' => 2, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->sender->drainAll()));

        self::assertSame(
            [[1, 10, null, 0], [1, 11, null, 0], [1, 12, 'waiting', 1], [2, 11, null, 0]],
            array_map(
                static fn(array $row): array => [RowCast::int($row['mapping_id'] ?? null), RowCast::int($row['media_title_id'] ?? null), $row['send_state'], RowCast::int($row['attempts'] ?? null) > 0 ? 1 : 0],
                $this->rows('SELECT mapping_id, media_title_id, send_state, attempts FROM tag_mapping_titles ORDER BY mapping_id, media_title_id'),
            ),
        );
    }

    /** Within one link, removals go before additions. */
    public function testRemovalsGoBeforeAdditions(): void
    {
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, 12, 1, 'remove', 'waiting', '2000-01-01')");

        self::assertSucceeded($this->sender->drainAll());

        self::assertSame(['remove', 'add'], array_column($this->gateway->applied, 'operation'));
    }

    /** The drain keeps claiming batches until nothing is owed. */
    public function testDrainAllKeepsClaimingUntilNothingIsOwed(): void
    {
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at)
            VALUES (1, 11, 1, 'remove', 'waiting', '2000-01-01'), (1, 12, 1, 'remove', 'waiting', '2000-01-01')");

        self::assertSame(['sent' => 3, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->sender->drainAll(1)));

        self::assertSame([], $this->rows('SELECT id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertCount(3, $this->gateway->applied);
    }

    /** Each batch reports what it sent and what failed. */
    public function testDrainAllReportsEachBatchToItsCaller(): void
    {
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, 12, 1, 'remove', 'waiting', '2000-01-01')");
        $this->gateway->refuseTitleIds = [12];
        $batches = [];

        self::assertSucceeded($this->sender->drainAll(1, static function (int $sent, int $failed) use (&$batches): void {
            $batches[] = [$sent, $failed];
        }));

        self::assertSame([[1, 0], [0, 1]], $batches);
    }

    /**
     * Two titles that one Sonarr item answers for, one with the tag on here and one with it off,
     * undo each other's send. The drain ends, because a pair sends at most twice in one drain.
     * SyncTitleTagsSystemTaskTest holds the case where the refresh reads both titles.
     */
    public function testTwoTitlesOfOneItemDoNotKeepADrainGoing(): void
    {
        $this->exec("UPDATE mediamanager_titles SET remote_id = '10' WHERE media_title_id = 11");
        $this->exec("UPDATE tag_connection_items SET remote_item_id = '10' WHERE media_title_id = 11");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (1, 11, 1, 'remove', 'waiting', '2000-01-01')");

        self::assertSucceeded($this->sender->drainAll(1));

        self::assertLessThanOrEqual(4, count($this->gateway->applied));
    }

    /** A link sends only to the items of its own connection, never to another Sonarr's. */
    public function testALinkSendsOnlyToItsOwnConnection(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr-4k', 'Sonarr 4K', 'sonarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES (10, 2, 'sonarr', '410', '[]', '2026-01-01', '2026-01-01')");
        $sender = $this->stackWith(StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr'),
            new Connection(id: 'sonarr-4k', name: 'Sonarr 4K', type: 'sonarr', enabled: true, address: 'localhost', port: 1, ssl: false, baseUrl: '', apiKey: 'test', webUrl: ''),
        ]))->sender;

        self::assertSucceeded($sender->drainAll());

        self::assertSame([[1]], array_map(static fn(array $applied): array => [$applied['connection_id']], $this->gateway->applied));
    }

    /** A copy sends nothing, and its send keeps the folder the app holds the series at. */
    public function testACopyIsMarkedWithTheFolderTheAppHolds(): void
    {
        $this->gateway->heldElsewhere = [10 => 'Sonarr holds series 5 at "/tv/Show", which is another folder than "/media/10".'];

        self::assertSucceeded($this->sender->drainAll());
        self::assertSucceeded($this->sender->drainAll());

        self::assertCount(1, $this->gateway->applied);
        $record = $this->rows('SELECT send_state, last_error FROM tag_mapping_titles WHERE id = 1')[0];
        self::assertSame('copy', $record['send_state']);
        self::assertStringContainsString('"/tv/Show"', RowCast::string($record['last_error'] ?? null));
    }

    /** A connection that cannot be reached fails the send, which spends an attempt and waits. */
    public function testAnUnreachableConnectionSpendsAnAttemptAndWaits(): void
    {
        $this->gateway->failApplyOnConnectionIds = [1];

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->sender->drainAll()));

        self::assertSame([['send_state' => 'waiting', 'attempts' => 1]], $this->rows('SELECT send_state, attempts FROM tag_mapping_titles WHERE id = 1'));
    }

    /** The run learns whether the sends that failed met no answer, so it can wait for what the monitor finds. */
    public function testTheRunLearnsWhichConnectionsGaveTheSendsNoAnswer(): void
    {
        $this->gateway->failApplyOnConnectionIds = [1];
        $sends = new \App\Library\TitleTags\State\UnansweredSends();
        $this->gateway->applyMeetsNoAnswer = true;
        self::assertSucceeded($this->sender->drainAll(unanswered: $sends));
        self::assertNotNull($sends->metAt(1));

        $this->exec("UPDATE tag_mapping_titles SET available_at = '2000-01-01' WHERE id = 1");
        $this->gateway->applyMeetsNoAnswer = false;
        self::assertSucceeded($this->sender->drainAll(unanswered: $sends));
        self::assertNull($sends->metAt(1), 'One send the connection answered with an error is a problem of the run.');
    }

    /**
     * A connection that is turned off sends nothing, and its sends wait untouched, with no attempt
     * spent, so they go at the first drain after it is turned on again rather than being refused
     * after a few syncs while it is off.
     */
    public function testASendToAConnectionTurnedOffWaitsUntouchedAndGoesWhenItIsOn(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 1');

        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 0], self::assertSucceeded($this->sender->drainAll()));
        self::assertSame([['send_state' => 'waiting', 'attempts' => 0, 'last_error' => null]], $this->rows('SELECT send_state, attempts, last_error FROM tag_mapping_titles WHERE id = 1'));
        self::assertSame([], $this->gateway->applied);

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 1');
        self::assertSame(1, self::assertSucceeded($this->sender->drainAll())['sent']);
    }

    /** A connection that is not set up sends nothing and spends an attempt. */
    public function testALinkOfAConnectionThatIsNotSetUpSendsNothing(): void
    {
        $sender = $this->stackWith(StubConnectionRegistry::empty())->sender;

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($sender->drainAll()));
        self::assertSame([], $this->gateway->applied);
    }

    /** A title Sonarr holds no item of has nothing to send, so its send fails rather than waits for ever. */
    public function testATitleTheConnectionDoesNotHoldHasNothingToSend(): void
    {
        $this->exec('DELETE FROM mediamanager_titles WHERE media_title_id = 10');

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($this->sender->drainAll()));
        self::assertSame([['last_error' => 'The connection has no item of this title to tag.']], $this->rows('SELECT last_error FROM tag_mapping_titles WHERE id = 1'));
    }

    /** A link that only pulls now sends nothing, and its sends are let go of while it keeps what it confirmed. */
    public function testALinkThatOnlyPullsLetsItsSendsGo(): void
    {
        $this->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 1");

        self::assertSucceeded($this->sender->drainAll());

        self::assertSame([], $this->gateway->applied);
        self::assertSame([['confirmed' => 0, 'send_state' => null]], $this->rows('SELECT confirmed, send_state FROM tag_mapping_titles WHERE id = 1'));
    }

    /**
     * Plex answers a write with no state, so the sender reads the label back: a label that holds
     * confirms the send, and a read-back that fails leaves it sent, never read as a removal (E7).
     */
    public function testAPlexSendIsConfirmedByItsReadBackAndAFailedOneStaysSent(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (3, 'bidirectional', 2, 'Kids', 'Kids', 1, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 2, 'plex', 'rk-10', 'series', '[]', '2026-01-01', '2026-01-01'), (11, 2, 'plex', 'rk-11', 'series', '[]', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (11, 1, 'person', '', '2026-01-01')");
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at)
            VALUES (3, 10, 0, 'add', 'waiting', '2000-01-01'), (3, 11, 0, 'add', 'waiting', '2000-01-01')");
        $this->gateway->holdsByItem = null;
        $this->gateway->confirms = false;
        $this->gateway->readBackHolds = ['rk-10' => true];
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSucceeded($sender->drainAll());

        self::assertSame([['rk-10', 'rk-11']], $this->gateway->readBacks);
        self::assertSame(
            [[10, 1, null], [11, 0, 'sent']],
            array_map(
                static fn(array $row): array => [RowCast::int($row['media_title_id'] ?? null), RowCast::int($row['confirmed'] ?? null), $row['send_state']],
                $this->rows('SELECT media_title_id, confirmed, send_state FROM tag_mapping_titles WHERE mapping_id = 3 ORDER BY media_title_id'),
            ),
        );
        self::assertSame([['media_title_id' => 10], ['media_title_id' => 11]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'));
    }

    /** A Plex read-back that does not answer leaves every send sent and changes no tag. */
    public function testAPlexReadBackThatFailsChangesNothing(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (3, 'bidirectional', 2, 'Kids', 'Kids', 1, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 2, 'plex', 'rk-10', 'series', '[]', '2026-01-01', '2026-01-01')");
        $this->exec('DELETE FROM tag_mapping_titles');
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (3, 10, 0, 'add', 'waiting', '2000-01-01')");
        $this->gateway->holdsByItem = null;
        $this->gateway->confirms = false;
        $this->gateway->readBackHolds = null;
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSucceeded($sender->drainAll());

        self::assertSame([['confirmed' => 0, 'send_state' => 'sent']], $this->rows('SELECT confirmed, send_state FROM tag_mapping_titles WHERE mapping_id = 3'));
        self::assertSame([['media_title_id' => 10]], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1'));
    }

    /**
     * A media server's sync reads an item again only when it changed there, so Sync Title Tags
     * reads the items no read answered since the update: each linked tag by the read-back, written
     * into the satellite and recorded as the first read, which changes no title. After it, a
     * change made in the server is read as that server's change. A read-back that fails leaves the
     * items unread for the next run.
     */
    public function testTheFirstReadOfAServerAfterTheUpdateReadsItsUnreadItems(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (3, 'bidirectional', 2, 'Kids', 'Kids', 1, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at)
            VALUES (10, 2, 'plex', 'rk-10', 'series', '[\"Kids\"]', '2026-01-01', '2026-01-01'), (11, 2, 'plex', 'rk-11', 'series', '[]', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (2, 10, 'rk-10', NULL), (2, 11, 'rk-11', NULL)");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed) VALUES (3, 10, NULL)");
        $this->gateway->confirms = false;
        $on = $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id');
        self::assertContains(['media_title_id' => 10], $on);
        self::assertNotContains(['media_title_id' => 11], $on);
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        $this->gateway->readBackHolds = null;
        self::assertSame(['read' => 0, 'waiting' => 1], self::assertSucceeded($sender->readUnreadServers()), 'the connection whose read failed waits, and is counted');
        self::assertSame([['n' => 2]], $this->rows('SELECT COUNT(*) AS n FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL'), 'a read-back that fails reads nothing');

        $this->gateway->readBacks = [];
        $this->gateway->readBackHolds = ['rk-10' => false, 'rk-11' => false];
        self::assertSame(2, self::readCount($sender->readUnreadServers()));

        self::assertSame([['rk-10', 'rk-11']], $this->gateway->readBacks);
        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL'));
        self::assertSame([['labels_json' => '[]']], $this->rows("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'rk-10'"), 'the satellite holds what Plex answered');
        self::assertSame($on, $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'), 'the first read changes no title');

        // Now a label a person adds in Plex is that server's change.
        $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Kids\"]' WHERE remote_id = 'rk-11'");
        self::assertSucceeded($this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->reads->record(2, [11], true));
        self::assertContains(['media_title_id' => 11], $this->rows('SELECT media_title_id FROM media_title_tags WHERE tag_id = 1 ORDER BY media_title_id'), 'the label added in Plex is an addition');
        self::assertSame(0, self::readCount($sender->readUnreadServers()), 'nothing is left unread');
    }

    /**
     * The first read asks each linked tag once for each library section, however many titles the
     * section holds, because reading every link once for each batch of titles made the first
     * Sync Title Tags after the update take hours on a library of tens of thousands of titles.
     */
    public function testTheFirstReadAsksEachLinkOnceForEachLibrarySection(): void
    {
        $this->plexWithUnreadTitles([[1, range(100, 399)], [2, range(400, 699)]]);
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (4, 'bidirectional', 2, 'Teens', 'Teens', 2, '2026-01-01', '2026-01-01')");
        $this->gateway->readBackHolds = array_fill_keys(array_map(static fn(int $id): string => 'rk-' . $id, range(100, 699)), false);
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSame(600, self::readCount($sender->readUnreadServers()));

        self::assertSame([300, 300, 300, 300], array_map(count(...), $this->gateway->readBacks), 'two links, two sections, one read each');
        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL'));
    }

    /** A label that got no answer leaves its section's titles unread, and the labels that were answered are kept. */
    public function testATitleIsReadOnlyWhenEveryLabelWasAnswered(): void
    {
        $this->plexWithUnreadTitles([[1, [100, 101]]]);
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (4, 'bidirectional', 2, 'Teens', 'Teens', 2, '2026-01-01', '2026-01-01')");
        $this->gateway->readBackHolds = ['rk-100' => true, 'rk-101' => false];
        $this->gateway->unansweredTags = ['Teens'];
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSame(0, self::readCount($sender->readUnreadServers()));
        self::assertSame([['n' => 2]], $this->rows('SELECT COUNT(*) AS n FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL'));
        self::assertSame([['labels_json' => '["Kids"]'], ['labels_json' => '[]']], $this->rows('SELECT labels_json FROM mediaserver_titles WHERE connection_id = 2 ORDER BY media_title_id'));

        $this->gateway->unansweredTags = [];
        self::assertSame(2, self::readCount($sender->readUnreadServers()));
        self::assertSame([['labels_json' => '["Kids","Teens"]'], ['labels_json' => '[]']], $this->rows('SELECT labels_json FROM mediaserver_titles WHERE connection_id = 2 ORDER BY media_title_id'));
    }

    /**
     * A label a person puts on a title, or takes off one, while the read runs stays as the person
     * left it, because the answer that arrives afterwards was given before the change.
     */
    public function testAChangeAPersonMakesDuringTheReadIsNotOverwritten(): void
    {
        $this->plexWithUnreadTitles([[1, [100, 101, 102]]]);
        $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Kids\",\"Mine\"]' WHERE remote_id = 'rk-101'");
        $this->gateway->readBackHolds = ['rk-100' => false, 'rk-101' => true, 'rk-102' => true];
        $this->gateway->whileReading = function (): void {
            $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Kids\"]' WHERE remote_id = 'rk-100'");
            $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Mine\"]' WHERE remote_id = 'rk-101'");
            $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Mine\"]' WHERE remote_id = 'rk-102'");
        };
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSame(3, self::readCount($sender->readUnreadServers()));

        self::assertSame(
            [['labels_json' => '["Kids"]'], ['labels_json' => '["Mine"]'], ['labels_json' => '["Mine","Kids"]']],
            $this->rows('SELECT labels_json FROM mediaserver_titles WHERE connection_id = 2 ORDER BY media_title_id'),
            'the first two keep the change, and the third gets the answer beside another label the person added',
        );
    }

    /**
     * The first read stops between library sections when Sync Title Tags is stopped or reaches its
     * time limit, keeps the sections it read, and the next run reads the rest.
     */
    public function testTheFirstReadStopsBetweenSectionsAndTheNextRunReadsTheRest(): void
    {
        $this->plexWithUnreadTitles([[1, [100, 101]], [2, [200, 201]]]);
        $this->gateway->readBackHolds = ['rk-100' => false, 'rk-101' => false, 'rk-200' => false, 'rk-201' => false];
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        // Asked once for the connection and once before each section: the second section is not read.
        $asked = 0;
        self::assertSame(2, self::readCount($sender->readUnreadServers(null, static function () use (&$asked): bool {
            return $asked++ < 2;
        })));
        self::assertSame(
            [['media_title_id' => 200], ['media_title_id' => 201]],
            $this->rows('SELECT media_title_id FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL ORDER BY media_title_id'),
        );

        self::assertSame(2, self::readCount($sender->readUnreadServers()));
        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM tag_connection_items WHERE connection_id = 2 AND tags_read_at IS NULL'));
    }

    /**
     * A Plex link keyed by the number of a label in the server's catalog reads, sends, and writes
     * the label's name, because Plex takes the text it is sent as the label: a link keyed by 77
     * would otherwise give every title a new label called 77.
     */
    public function testAPlexLinkKeyedByALabelNumberSendsAndReadsTheLabelsName(): void
    {
        $this->plexWithUnreadTitles([[1, [100]]]);
        $this->exec("UPDATE tag_mappings SET remote_key = '77' WHERE id = 3");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '77', 'Kids')");
        $this->gateway->readBackHolds = ['rk-100' => true];
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSame(1, self::readCount($sender->readUnreadServers()));
        self::assertSame([['labels_json' => '["Kids"]']], $this->rows("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'rk-100'"), 'the satellite holds the label as Plex names it');

        $this->exec("UPDATE tag_mapping_titles SET send_operation = 'remove', send_state = 'waiting', available_at = '2000-01-01' WHERE mapping_id = 3 AND media_title_id = 100");
        $this->gateway->ensured = [];
        self::assertSucceeded($sender->drainAll());
        self::assertSame([['Kids', 'Kids']], array_values(array_filter($this->gateway->ensured, static fn(array $call): bool => $call[0] !== '1' && $call[0] !== '2')));
        $last = end($this->gateway->applied);
        self::assertNotFalse($last);
        self::assertSame(['remove', 'Kids'], [$last['operation'], $last['tag']]);
    }

    /**
     * A link keyed by a label's number keeps naming that label after an earlier send made a label
     * whose name is that number, as Tabularr did before it sent the label's name: the number of a
     * label in the catalog wins over a label named by the same digits.
     */
    public function testAPlexLinkKeyedByALabelNumberNamesThatLabelOverALabelNamedByTheNumber(): void
    {
        $this->plexWithUnreadTitles([[1, [100]]]);
        $this->exec("UPDATE tag_mappings SET remote_key = '77' WHERE id = 3");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (2, 'plex', '77', 'Kids'), (2, 'plex', '90', '77')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (100, 1, 'person', '', '2026-01-01')");
        $this->exec("UPDATE tag_connection_items SET tags_read_at = '2026-01-01' WHERE media_title_id = 100");
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, available_at) VALUES (3, 100, 0, 'add', 'waiting', '2000-01-01')");
        $this->gateway->readBackHolds = ['rk-100' => true];
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;

        self::assertSucceeded($sender->drainAll());

        $last = end($this->gateway->applied);
        self::assertNotFalse($last);
        self::assertSame(['add', 'Kids'], [$last['operation'], $last['tag']]);
        self::assertSame([['labels_json' => '["Kids"]']], $this->rows("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'rk-100'"));
    }

    /**
     * The 613 case: a Plex link keyed by the number of its label Kids, where an earlier send left a
     * label named by that number, in automatic mode. A person adds Kids to a title here, and one
     * Sync Title Tags syncs the catalog, sends the label, reads it back, and reads Plex. The read
     * finds no change made in Plex, so no tag is turned on and the history holds only the person's
     * addition. Before the fix the catalog sync took Kids for a new label and made it a second tag,
     * which every send of the first then turned on as a change made in Plex.
     */
    public function testAPersonsChangeSentAndReadBackInOneSyncIsNoChangeMadeInTheConnection(): void
    {
        $this->plexKeyedByLabelNumber();
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;
        self::assertSucceeded($this->fixture->settings->save(2, ['mode' => 'automatic', 'direction' => 'both']));

        self::assertSucceeded($this->stack->changes->apply([TitleTagChange::add(11, 3, TitleTagSource::person())]));
        self::assertSucceeded($this->fixture->engine->apply(2));
        self::assertSucceeded($sender->drainAll());
        $read = self::assertSucceeded($this->stack->reads->readTags(null, null, [2]));

        self::assertSame(['mappings' => 1, 'added' => 0, 'removed' => 0], $read);
        self::assertSame([['remote_key' => '77', 'tag_id' => 3]], $this->rows('SELECT remote_key, tag_id FROM tag_mappings WHERE connection_id = 2'), 'the catalog sync made no second link of Kids');
        self::assertSame([['labels_json' => '["Kids"]']], $this->rows("SELECT labels_json FROM mediaserver_titles WHERE remote_id = 'rk-11'"), 'Plex holds what was sent');
        self::assertSame(
            [['media_title_id' => 10, 'source_kind' => 'person'], ['media_title_id' => 11, 'source_kind' => 'person']],
            $this->rows('SELECT media_title_id, source_kind FROM runtime.title_tag_changes WHERE tag_id >= 3 ORDER BY media_title_id'),
        );
    }

    /** After the send, a label a person adds in Plex itself is still that server's change. */
    public function testALabelAddedInThePlexAfterTheSendIsStillAnAdditionMadeThere(): void
    {
        $this->plexKeyedByLabelNumber();
        $sender = $this->stackWith(StubConnectionRegistry::withTypes('sonarr', 'plex'))->sender;
        self::assertSucceeded($this->fixture->settings->save(2, ['mode' => 'automatic', 'direction' => 'both']));
        self::assertSucceeded($this->stack->changes->apply([TitleTagChange::add(11, 3, TitleTagSource::person())]));
        self::assertSucceeded($this->fixture->engine->apply(2));
        self::assertSucceeded($sender->drainAll());
        self::assertSucceeded($this->stack->reads->readTags(null, null, [2]));

        $this->exec("UPDATE mediaserver_titles SET labels_json = '[\"Kids\"]' WHERE remote_id = 'rk-12'");
        $read = self::assertSucceeded($this->stack->reads->readTags([12], null, [2], true));

        self::assertSame(['mappings' => 1, 'added' => 1, 'removed' => 0], $read);
        self::assertSame(
            [['media_title_id' => 12, 'source_kind' => 'connection', 'source_key' => '2']],
            $this->rows("SELECT media_title_id, source_kind, source_key FROM runtime.title_tag_changes WHERE tag_id = 3 AND media_title_id = 12"),
        );
    }

    /**
     * A Plex connection with the tag Kids, number 3, linked Both Ways as link 3 by the number 77 of
     * its label Kids. The catalog also lists label 90 named 77, which an earlier send made. Titles
     * 10, 11, and 12 each have one Plex item read before: title 10 holds the label named 77 and
     * has Kids here by a person's change, and titles 11 and 12 hold no label.
     */
    private function plexKeyedByLabelNumber(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (3, 'kids', 'Kids', 'kids', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (3, 'bidirectional', 2, '77', 'Kids', 3, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES (2, 'plex', '77', 'Kids', 0), (2, 'plex', '90', '77', 1)");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, labels_json, created_at, updated_at) VALUES
            (10, 2, 'plex', 'rk-10', 'series', '[\"77\"]', '2026-01-01', '2026-01-01'),
            (11, 2, 'plex', 'rk-11', 'series', '[]', '2026-01-01', '2026-01-01'),
            (12, 2, 'plex', 'rk-12', 'series', '[]', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES
            (2, 10, 'rk-10', '2026-01-01'), (2, 11, 'rk-11', '2026-01-01'), (2, 12, 'rk-12', '2026-01-01')");
        self::assertSucceeded($this->stack->changes->apply([TitleTagChange::add(10, 3, TitleTagSource::person())]));
        $this->exec("UPDATE tag_mapping_titles SET confirmed = 1, confirmed_at = '2026-01-01', send_operation = NULL, send_state = NULL WHERE mapping_id = 3 AND media_title_id = 10");
        $this->gateway->holdsByItem = null;
        $this->gateway->confirms = false;
        $this->gateway->readBackHolds = ['rk-11' => true];
    }

    /**
     * The titles a first read read, from its answer, which also counts the connections whose read waits.
     *
     * @param Result<array{read: int, waiting: int}> $read
     */
    private static function readCount(Result $read): int
    {
        $value = self::assertSucceeded($read);
        self::assertIsArray($value);

        return Cast::toInt($value['read'] ?? null);
    }

    /**
     * A Plex connection with link 3 for tag 1 keyed by the label Kids, and one unread item for each
     * title named, in the library section it is listed under.
     *
     * @param list<array{int, list<int>}> $titlesBySection each library section and its titles
     */
    private function plexWithUnreadTitles(array $titlesBySection): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex', 'Plex', 'plex')");
        $this->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at) VALUES (3, 'bidirectional', 2, 'Kids', 'Kids', 1, '2026-01-01', '2026-01-01')");
        foreach ($titlesBySection as [$section, $titleIds]) {
            foreach ($titleIds as $id) {
                $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                    VALUES ({$id}, 'Title {$id}', 'title {$id}', '/media/{$id}', 'movie', '2026-01-01', '2026-01-01')");
                $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
                    VALUES ({$id}, 2, 'plex', 'rk-{$id}', '{$section}', 'movie', '[]', '2026-01-01', '2026-01-01')");
                $this->exec("INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at) VALUES (2, {$id}, 'rk-{$id}', NULL)");
            }
        }
        $this->gateway->holdsByItem = null;
        $this->gateway->confirms = false;
        $this->gateway->readBacks = [];
    }

    /** The drain's closing sentence counts what it sent, what waits after a failure, and what a held link keeps. */
    public function testTheDrainSentenceCountsEachKind(): void
    {
        self::assertSame('0 tag sends made, 0 waiting after a failure.', TitleTagSender::drainSentence(0, 0, 0));
        self::assertStringStartsWith('2 tag sends made, 1 waiting after a failure', TitleTagSender::drainSentence(2, 1, 3));
    }

    /** A record that names the send a read answered is settled by the next read, not by the sender. */
    public function testASentSendIsSettledByTheNextRead(): void
    {
        $this->gateway->holdsByItem = null;
        $this->gateway->confirms = true;

        self::assertSucceeded($this->sender->drainAll());
        self::assertSame([['send_state' => 'sent']], $this->rows('SELECT send_state FROM tag_mapping_titles WHERE id = 1'));

        $this->exec("UPDATE mediamanager_titles SET tags_json = '[1]' WHERE media_title_id = 10");
        self::assertSucceeded($this->stack->reads->readTags([10], null, [1], true));

        self::assertSame([['confirmed' => 1, 'send_state' => null]], $this->rows('SELECT confirmed, send_state FROM tag_mapping_titles WHERE id = 1'));
    }

    private function stackWith(?StubConnectionRegistry $connections = null, ?StubMediaServerPause $pause = null): TitleTagStackFactory
    {
        return new TitleTagStackFactory($this->main, $this->logger, $this->factory, $this->transaction, $this->gateway, $connections ?? StubConnectionRegistry::withTypes('sonarr'), null, $pause);
    }

    /** @return list<array{0: string, 1: string, 2: list<int>}> each write's operation, tag, and titles */
    private function applied(): array
    {
        return array_map(static fn(array $applied): array => [$applied['operation'], $applied['tag'], $applied['title_ids']], $this->gateway->applied);
    }
}
