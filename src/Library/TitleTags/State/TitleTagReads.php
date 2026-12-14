<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\TitleTagInboundSync;
use App\MediaServer\MediaServerService;

/**
 * The one authority that records what a connection holds, which is the read rule of
 * docs/TITLE_TAG_SYNC.md "A read".
 *
 * A read is any request that answered an item's tags: a library sync of Plex, Jellyfin, or Emby,
 * the tag refresh or library sync of Sonarr, Radarr, or Lidarr, and the answer an app gives a send.
 * The reader writes the answer into the satellite columns first, and then calls {@see record()} for
 * the titles the read named. For each link of the connection and each title, the item's tags now
 * are held against what the link last confirmed:
 *
 * | What the read says | What follows |
 * |---|---|
 * | Every item holds what a waiting or sent send of the link asked for | The send is confirmed, no change. |
 * | The title has no item the connection answered before | A tag the item holds is an addition made in that connection. Nothing held is no removal. |
 * | The first read of the title's items after the update, of a link the update gave a record | Recorded as confirmed, no change. A link made after the update reads as a new link. |
 * | None of the items answered before is in the read: the server made the item again | Recorded as confirmed, no change, and the comparison sends the title's state to it. |
 * | A send of the link waits or was sent, and the items do not hold what it asked for | No change, and a sent send that a fresh read does not find counts an attempt. |
 * | The item holds a tag it did not hold at the last confirmed read | Added in that connection. |
 * | The item lacks a tag it held at the last confirmed read | Removed in that connection. |
 *
 * A change from a link that only pushes changes nothing here: the comparison sends the state back.
 * A hidden pair is neither read nor recorded, a held link reads nothing, and a connection that is
 * turned off reads nothing, so a change made there while it was off is read when it is on again.
 *
 * A read that failed, timed out, or did not cover a library calls nothing for it, and a title
 * whose items a read did not answer has none in the satellite, so it is no part of the read.
 *
 * A fresh read is one that asked the connection just now. A read from the satellite alone, which a
 * new link, an import, a library scan, and Show Here make, is not fresh: it skips the items no read
 * has answered since the update, because the satellite held Plex's sends as done before it, and it
 * counts no attempt of a send.
 */
final class TitleTagReads implements TitleTagInboundSync
{
    private const array SETUP = [
        'DROP TABLE IF EXISTS temp.read_links',
        'DROP TABLE IF EXISTS temp.read_titles',
        'DROP TABLE IF EXISTS temp.read_pairs',
        'CREATE TEMP TABLE read_links (mapping_id INTEGER PRIMARY KEY, tag_id INTEGER NOT NULL, direction TEXT NOT NULL)',
        'CREATE TEMP TABLE read_titles (media_title_id INTEGER PRIMARY KEY, kind TEXT NOT NULL)',
        'CREATE TEMP TABLE read_pairs (
            mapping_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, direction TEXT NOT NULL,
            kind TEXT NOT NULL, held_now INTEGER NOT NULL, all_hold INTEGER NOT NULL, held_kept INTEGER NOT NULL,
            record_id INTEGER, confirmed INTEGER, confirmed_at TEXT, send_operation TEXT, send_state TEXT, attempts INTEGER,
            action TEXT, PRIMARY KEY (mapping_id, media_title_id)) WITHOUT ROWID',
    ];

    private const array TEARDOWN = [
        'DROP TABLE IF EXISTS temp.read_links',
        'DROP TABLE IF EXISTS temp.read_titles',
        'DROP TABLE IF EXISTS temp.read_pairs',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagChanges $changes,
        private readonly TitleTagSends $sends,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records the read of every connection named, or of every connection with links, for the
     * titles named or every title. See {@see TitleTagInboundSync}.
     *
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function readTags(?array $mediaTitleIds = null, ?array $mappingIds = null, ?array $connectionIds = null, bool $fresh = false): Result
    {
        if ($mediaTitleIds !== null) {
            $mediaTitleIds = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
            if ($mediaTitleIds === []) {
                return Result::successWithArray(['mappings' => 0, 'added' => 0, 'removed' => 0], 'No titles were read.', LogLevel::Debug);
            }
        }
        $connections = $this->connectionsToRead($mappingIds, $connectionIds);
        if ($connections->isFailure()) {
            return $connections;
        }

        $links = 0;
        $added = 0;
        $removed = 0;
        foreach ($connections->getValue() as $connectionId) {
            $read = $this->record($connectionId, $mediaTitleIds, $fresh, $mappingIds);
            if ($read->isFailure()) {
                return $read;
            }
            /** @var TitleTagReadOutcome $outcome */
            $outcome = $read->getValue();
            $links += $outcome->links;
            $added += $outcome->added;
            $removed += $outcome->removed;
        }

        return Result::successWithArray(
            ['mappings' => $links, 'added' => $added, 'removed' => $removed],
            sprintf('Read %d link(s): %s tag(s) added and %s removed in a connection.', $links, CountFormatter::format($added), CountFormatter::format($removed)),
            $added === 0 && $removed === 0 ? LogLevel::Debug : LogLevel::Info,
        );
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     * @return Result<array{mappings: int, added: int, removed: int}>
     */
    public function recordEditThere(int $connectionId, int $mediaTitleId, array $before, array $after, ?int $userId = null): Result
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        $links = $this->runner->fetchAll(
            "SELECT tag_id, remote_key FROM tag_mappings
              WHERE connection_id = :connection_id AND enabled = 1 AND direction IN ('inbound', 'bidirectional')",
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'links of the edited connection',
            LogCategory::forClass(self::class),
        );
        if ($links->isFailure()) {
            return $links;
        }
        $source = TitleTagSource::person($userId, $connectionId);
        $changes = [];
        foreach ($links->getValue() as $link) {
            $key = RowCast::string($link['remote_key'] ?? null);
            $tagId = RowCast::int($link['tag_id'] ?? null);
            if (in_array($key, $added, true)) {
                $changes[] = TitleTagChange::add($mediaTitleId, $tagId, $source);
            } elseif (in_array($key, $removed, true)) {
                $changes[] = TitleTagChange::remove($mediaTitleId, $tagId, $source);
            }
        }
        $applied = $this->changes->apply($changes);
        if ($applied->isFailure()) {
            return $applied;
        }

        return $this->readTags([$mediaTitleId], null, [$connectionId], true);
    }

    /**
     * Records one connection's read of the titles named, or of every title it has.
     *
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @return Result<TitleTagReadOutcome>
     */
    public function record(int $connectionId, ?array $mediaTitleIds, bool $fresh, ?array $mappingIds = null): Result
    {
        $outcome = $this->mediaWriteTransaction->run(fn(): Result => $this->recordInTransaction($connectionId, $mediaTitleIds, $fresh, $mappingIds))
            ?? Result::databaseFailure('The tag read transaction failed.');
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::class));
        }

        return $outcome;
    }

    /**
     * Records the read-back of one link's send: for each title, whether every item, and whether
     * any item, holds the link's tag now. A read-back answers one tag, so it confirms or refuses
     * the send and records the pair, and reads nothing else of the items.
     *
     * @param array<int, array{all: bool, any: bool}> $heldByTitle
     * @return Result<array{applied: int, unconfirmed: int, refused: int}>
     */
    public function confirmSends(int $mappingId, array $heldByTitle): Result
    {
        if ($heldByTitle === []) {
            return Result::successWithArray(['applied' => 0, 'unconfirmed' => 0, 'refused' => 0]);
        }
        $rows = [];
        foreach ($heldByTitle as $titleId => $held) {
            $rows[] = ['t' => $titleId, 'all' => $held['all'] ? 1 : 0, 'any' => $held['any'] ? 1 : 0];
        }
        $json = Json::encodeValue($rows) ?? '[]';
        $now = DbClock::now();

        $outcome = $this->mediaWriteTransaction->run(function () use ($mappingId, $json, $now): Result {
            $steps = [
                'DROP TABLE IF EXISTS temp.read_back',
                'CREATE TEMP TABLE read_back (mapping_id INTEGER NOT NULL, media_title_id INTEGER PRIMARY KEY, all_hold INTEGER NOT NULL,
                    any_hold INTEGER NOT NULL, action TEXT)',
            ];
            foreach ($steps as $sql) {
                /* sql-identifier: both statements are literals of this method */
                $made = $this->runner->execute($sql, [], 'read-back setup', LogCategory::forClass(self::class));
                if ($made->isFailure()) {
                    return $made;
                }
            }
            $loaded = $this->runner->execute(
                "INSERT INTO temp.read_back (mapping_id, media_title_id, all_hold, any_hold)
                 SELECT :mapping_id, json_extract(value, '$.t'), json_extract(value, '$.all'), json_extract(value, '$.any') FROM json_each(:rows)",
                [':rows' => [$json, SQLITE3_TEXT], ':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
                'load read-back',
                LogCategory::forClass(self::class),
            );
            if ($loaded->isFailure()) {
                return $loaded;
            }
            $marked = $this->runner->execute(
                "UPDATE temp.read_back SET action = (
                    SELECT CASE
                               WHEN r.send_state NOT IN ('waiting', 'sent') OR r.send_state IS NULL THEN 'record'
                               WHEN (r.send_operation = 'add' AND read_back.all_hold = 1)
                                 OR (r.send_operation = 'remove' AND read_back.any_hold = 0) THEN 'applied'
                               WHEN r.send_state = 'sent' THEN 'unconfirmed'
                               ELSE 'record'
                           END
                      FROM tag_mapping_titles r WHERE r.mapping_id = :mapping_id AND r.media_title_id = read_back.media_title_id)",
                [':mapping_id' => [$mappingId, SQLITE3_INTEGER]],
                'judge read-back',
                LogCategory::forClass(self::class),
            );
            if ($marked->isFailure()) {
                return $marked;
            }
            $recorded = $this->runner->execute(
                "UPDATE tag_mapping_titles
                    SET confirmed = (SELECT CASE WHEN b.all_hold = 1 THEN 1 WHEN b.any_hold = 1 THEN 2 ELSE 0 END
                                       FROM temp.read_back b WHERE b.media_title_id = tag_mapping_titles.media_title_id),
                        confirmed_at = :now
                  WHERE mapping_id = :mapping_id AND media_title_id IN (SELECT media_title_id FROM temp.read_back)",
                [':mapping_id' => [$mappingId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
                'record read-back',
                LogCategory::forClass(self::class),
            );
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $applied = $this->sends->settle(TitleTagSends::READ_BACK_TABLE, $now);
            if ($applied->isFailure()) {
                return $applied;
            }

            return $this->runner->execute('DROP TABLE IF EXISTS temp.read_back', [], 'read-back teardown', LogCategory::forClass(self::class))
                ->isFailure() ? Result::databaseFailure('The read-back table could not be dropped.') : $applied;
        }) ?? Result::databaseFailure('The read-back transaction failed.');
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::class));
        }

        return $outcome;
    }

    /**
     * @param list<int>|null $mediaTitleIds
     * @param list<int>|null $mappingIds
     * @return Result<TitleTagReadOutcome>
     */
    private function recordInTransaction(int $connectionId, ?array $mediaTitleIds, bool $fresh, ?array $mappingIds): Result
    {
        $category = LogCategory::forClass(self::class);
        /* sql-identifier: ConnectionInUseSql builds the test from a literal column */
        $connection = $this->runner->fetchOne(
            'SELECT type FROM connections c WHERE c.id = :id AND ' . ConnectionInUseSql::predicate('c.id'),
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'connection read',
            $category,
        );
        if ($connection->isFailure()) {
            return $connection;
        }
        $type = RowCast::string($connection->getValue()['type'] ?? null);
        if ($type === '') {
            return Result::successWithObject(new TitleTagReadOutcome(), 'The connection is turned off, so its read records nothing.', LogLevel::Debug);
        }
        $mediaServer = MediaServerService::tryFrom($type) !== null;
        $artists = $mediaServer ? Result::successWithBool(false) : TitleTagLinkMatch::tagsArtists($this->runner, $connectionId);
        if ($artists->isFailure()) {
            return $artists;
        }
        $lidarr = $artists->getValue();

        foreach (self::SETUP as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $made = $this->runner->execute($sql, [], 'read setup', $category);
            if ($made->isFailure()) {
                return $made;
            }
        }
        $linkScope = $mappingIds === null ? '' : ' AND m.id IN (SELECT value FROM json_each(:mapping_ids))';
        $linkBindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        if ($mappingIds !== null) {
            $linkBindings[':mapping_ids'] = [Json::encodeValue(array_values($mappingIds)) ?? '[]', SQLITE3_TEXT];
        }
        /* sql-identifier: the link scope is one of two literals, and HeldTagLink builds its test from a literal alias */
        $links = $this->runner->execute(
            'INSERT INTO temp.read_links (mapping_id, tag_id, direction)
             SELECT m.id, m.tag_id, m.direction FROM tag_mappings m
              WHERE m.connection_id = :connection_id AND m.enabled = 1 AND ' . HeldTagLink::pullsSql('m') . $linkScope,
            $linkBindings,
            'links read',
            $category,
        );
        if ($links->isFailure()) {
            return $links;
        }
        $linkIds = $this->runner->fetchAll('SELECT mapping_id FROM temp.read_links', [], 'link ids', $category);
        if ($linkIds->isFailure()) {
            return $linkIds;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['mapping_id'] ?? null), $linkIds->getValue());
        $matched = TitleTagLinkMatch::build($this->runner, $connectionId, $mediaServer, $ids, $mediaTitleIds);
        if ($matched->isFailure()) {
            return $matched;
        }

        $now = DbClock::now();
        $connectionBinding = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $titles = $this->runner->execute(
            "INSERT INTO temp.read_titles (media_title_id, kind)
             SELECT t.media_title_id,
                    CASE
                        WHEN NOT EXISTS (SELECT 1 FROM tag_connection_items k
                                          WHERE k.connection_id = :connection_id AND k.media_title_id = t.media_title_id) THEN 'new'
                        WHEN NOT EXISTS (SELECT 1 FROM tag_connection_items k
                                          WHERE k.connection_id = :connection_id AND k.media_title_id = t.media_title_id
                                            AND k.tags_read_at IS NOT NULL) THEN 'unread'
                        WHEN NOT EXISTS (SELECT 1 FROM tag_connection_items k JOIN temp.link_items i
                                            ON i.media_title_id = k.media_title_id AND i.remote_item_id = k.remote_item_id
                                          WHERE k.connection_id = :connection_id AND k.media_title_id = t.media_title_id) THEN 'remade'
                        ELSE 'normal'
                    END
               FROM (SELECT DISTINCT media_title_id FROM temp.link_items) t",
            $connectionBinding,
            'read titles',
            $category,
        );
        if ($titles->isFailure()) {
            return $titles;
        }
        if (!$fresh) {
            // The satellite alone says nothing new about an item no read answered since the update.
            $skipped = $this->runner->execute("DELETE FROM temp.read_titles WHERE kind = 'unread'", [], 'skip unread items', $category);
            if ($skipped->isFailure()) {
                return $skipped;
            }
        }

        $pairs = $this->runner->execute(
            "INSERT INTO temp.read_pairs (mapping_id, media_title_id, tag_id, direction, kind, held_now, all_hold, held_kept,
                                          record_id, confirmed, confirmed_at, send_operation, send_state, attempts)
             SELECT l.mapping_id, rt.media_title_id, l.tag_id, l.direction, rt.kind,
                    EXISTS (SELECT 1 FROM temp.link_item_held h WHERE h.mapping_id = l.mapping_id AND h.media_title_id = rt.media_title_id),
                    NOT EXISTS (SELECT 1 FROM temp.link_items i WHERE i.media_title_id = rt.media_title_id
                                   AND NOT EXISTS (SELECT 1 FROM temp.link_item_held h
                                                    WHERE h.mapping_id = l.mapping_id AND h.media_title_id = i.media_title_id
                                                      AND h.remote_item_id = i.remote_item_id)),
                    EXISTS (SELECT 1 FROM temp.link_item_held h JOIN tag_connection_items k
                               ON k.connection_id = :connection_id AND k.media_title_id = h.media_title_id AND k.remote_item_id = h.remote_item_id
                            WHERE h.mapping_id = l.mapping_id AND h.media_title_id = rt.media_title_id),
                    r.id, r.confirmed, r.confirmed_at, r.send_operation, r.send_state, r.attempts
               FROM (SELECT mapping_id, media_title_id FROM temp.link_item_held
                     UNION
                     SELECT r.mapping_id, r.media_title_id FROM tag_mapping_titles r
                      WHERE r.mapping_id IN (SELECT mapping_id FROM temp.read_links)
                        AND r.media_title_id IN (SELECT media_title_id FROM temp.read_titles)) p
               JOIN temp.read_links l ON l.mapping_id = p.mapping_id
               JOIN temp.read_titles rt ON rt.media_title_id = p.media_title_id
               LEFT JOIN tag_mapping_titles r ON r.mapping_id = p.mapping_id AND r.media_title_id = p.media_title_id
              WHERE NOT EXISTS (SELECT 1 FROM tag_mapping_exclusions hidden
                                 WHERE hidden.mapping_id = p.mapping_id AND hidden.media_title_id = p.media_title_id)",
            $connectionBinding,
            'read pairs',
            $category,
        );
        if ($pairs->isFailure()) {
            return $pairs;
        }

        // A new album of an artist Lidarr already tags takes the artist's tag only when every
        // other album of the artist carries it, so a tag given album by album does not spread.
        $everySibling = $lidarr
            ? "NOT EXISTS (SELECT 1 FROM mediamanager_titles own
                             JOIN mediamanager_titles sibling ON sibling.connection_id = own.connection_id
                              AND sibling.artist_remote_id = own.artist_remote_id AND sibling.media_title_id <> own.media_title_id
                             JOIN tag_connection_items known ON known.connection_id = own.connection_id
                              AND known.media_title_id = sibling.media_title_id AND known.tags_read_at IS NOT NULL
                            WHERE own.connection_id = :connection_id AND own.media_title_id = read_pairs.media_title_id
                              AND NOT EXISTS (SELECT 1 FROM media_title_tags sibling_on
                                               WHERE sibling_on.media_title_id = sibling.media_title_id AND sibling_on.tag_id = read_pairs.tag_id))"
            : '1';
        $sentAction = $fresh ? "WHEN send_state = 'sent' THEN 'unconfirmed'" : '';
        /* sql-identifier: the sibling test and the sent branch are literals chosen above */
        $judged = $this->runner->execute(
            "UPDATE temp.read_pairs SET action = CASE
                 WHEN send_state IN ('waiting', 'sent')
                      AND ((send_operation = 'add' AND all_hold = 1) OR (send_operation = 'remove' AND held_now = 0)) THEN 'applied'
                 WHEN kind = 'remade' THEN 'record'
                 WHEN kind = 'unread' AND record_id IS NOT NULL THEN 'record'
                 WHEN kind IN ('new', 'unread') THEN CASE WHEN held_now = 1 AND {$everySibling} THEN 'added' ELSE 'record' END
                 {$sentAction}
                 WHEN send_state IN ('waiting', 'sent') THEN 'record'
                 WHEN held_kept = 1 AND COALESCE(confirmed, 0) = 0 THEN 'added'
                 WHEN held_kept = 0 AND COALESCE(confirmed, 0) IN (1, 2) THEN 'removed'
                 ELSE 'record'
             END",
            $lidarr ? $connectionBinding : [],
            'judge reads',
            $category,
        );
        if ($judged->isFailure()) {
            return $judged;
        }

        $changes = $this->changesOf($connectionId);
        if ($changes->isFailure()) {
            return $changes;
        }

        $writes = [
            // What the connection holds now, for every pair the read judged. A pair with no row and
            // nothing held stays without one, which reads as not held.
            [
                'INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, confirmed_at)
                 SELECT mapping_id, media_title_id, CASE WHEN all_hold = 1 THEN 1 WHEN held_now = 1 THEN 2 ELSE 0 END, :now FROM temp.read_pairs
                  WHERE record_id IS NOT NULL OR held_now = 1
                 ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET confirmed = excluded.confirmed, confirmed_at = excluded.confirmed_at',
                [':now' => [$now, SQLITE3_TEXT]],
            ],
        ];
        foreach ($writes as [$sql, $bindings]) {
            /* sql-identifier: every statement is a literal of this method */
            $written = $this->runner->execute($sql, $bindings, 'record reads', $category);
            if ($written->isFailure()) {
                return $written;
            }
        }
        $settled = $this->sends->settle(TitleTagSends::READ_TABLE, $now);
        if ($settled->isFailure()) {
            return $settled;
        }

        $items = $this->recordItems($connectionId, $fresh, $now);
        if ($items->isFailure()) {
            return $items;
        }

        $applied = $this->changes->applyInTransaction($changes->getValue());
        if ($applied->isFailure()) {
            return $applied;
        }
        /** @var TitleTagChangeOutcome $changed */
        $changed = $applied->getValue();

        // The comparison of everything the read recorded without a change, and of every tag that
        // is on for a title it read: a new or made-again item gets the title's state, a push-only
        // link gets the state back, and a refused send is let go of once the connection agrees.
        $owed = $this->sends->oweSelected(
            "SELECT DISTINCT media_title_id, tag_id FROM temp.read_pairs
              WHERE action NOT IN ('added', 'removed') OR direction = 'outbound'
             UNION
             SELECT t.media_title_id, t.tag_id FROM media_title_tags t
              WHERE t.media_title_id IN (SELECT media_title_id FROM temp.read_titles)
                AND t.tag_id IN (SELECT tag_id FROM temp.read_links)",
        );
        if ($owed->isFailure()) {
            return $owed;
        }

        foreach (self::TEARDOWN as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $dropped = $this->runner->execute($sql, [], 'read teardown', $category);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }
        $linkMatch = TitleTagLinkMatch::drop($this->runner);
        if ($linkMatch->isFailure()) {
            return $linkMatch;
        }

        $outcome = new TitleTagReadOutcome(count($ids), $changed->added, $changed->removed, $changed->lostConflicts, $changed->changedTitleIds);

        return Result::successWithObject(
            $outcome,
            sprintf('Read %d link(s) of connection %d: %s added and %s removed there.', count($ids), $connectionId, CountFormatter::format($changed->added), CountFormatter::format($changed->removed)),
            $changed->changed() === 0 ? LogLevel::Debug : LogLevel::Info,
        );
    }

    /**
     * The changes the read found in links that pull, each with the time of the pair's previous
     * confirmed read, which a conflict is judged against.
     *
     * @return Result<list<TitleTagChange>>
     */
    private function changesOf(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT media_title_id, tag_id, action, confirmed_at FROM temp.read_pairs
              WHERE action IN ('added', 'removed') AND direction IN ('inbound', 'bidirectional')
              ORDER BY media_title_id, tag_id",
            [],
            'changes read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $source = TitleTagSource::connection($connectionId);
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[] = new TitleTagChange(
                RowCast::int($row['media_title_id'] ?? null),
                RowCast::int($row['tag_id'] ?? null),
                RowCast::string($row['action'] ?? null) === 'added',
                $source,
                RowCast::nullableString($row['confirmed_at'] ?? null),
            );
        }

        return Result::successWithArray($out);
    }

    /**
     * Records the items the read answered. A fresh read stamps every item of its titles with the
     * time of the read and forgets an item the title no longer has there. A read from the
     * satellite adds only the items no read recorded yet.
     *
     * @return Result<int>
     */
    private function recordItems(int $connectionId, bool $fresh, string $now): Result
    {
        $binding = [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]];
        $statements = $fresh
            ? [
                'DELETE FROM tag_connection_items
                  WHERE connection_id = :connection_id
                    AND media_title_id IN (SELECT media_title_id FROM temp.read_titles)
                    AND NOT EXISTS (SELECT 1 FROM temp.link_items i
                                     WHERE i.media_title_id = tag_connection_items.media_title_id
                                       AND i.remote_item_id = tag_connection_items.remote_item_id)',
                'INSERT INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
                 SELECT :connection_id, i.media_title_id, i.remote_item_id, :now FROM temp.link_items i
                  WHERE i.media_title_id IN (SELECT media_title_id FROM temp.read_titles)
                 ON CONFLICT (connection_id, media_title_id, remote_item_id) DO UPDATE SET tags_read_at = excluded.tags_read_at',
            ]
            : [
                'INSERT OR IGNORE INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
                 SELECT :connection_id, i.media_title_id, i.remote_item_id, :now FROM temp.link_items i
                  WHERE i.media_title_id IN (SELECT media_title_id FROM temp.read_titles)',
            ];
        foreach ($statements as $sql) {
            /* sql-identifier: every statement is a literal of this method */
            $ran = $this->runner->execute(
                $sql,
                str_contains($sql, ':now') ? $binding : [':connection_id' => $binding[':connection_id']],
                'record items',
                LogCategory::forClass(self::class),
            );
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        return Result::successWithInt(0);
    }

    /**
     * The connections a read covers: those named, those of the links named, or every
     * connection with a link.
     *
     * @param list<int>|null $mappingIds
     * @param list<int>|null $connectionIds
     * @return Result<list<int>>
     */
    private function connectionsToRead(?array $mappingIds, ?array $connectionIds): Result
    {
        if ($connectionIds !== null && $mappingIds === null) {
            return Result::successWithArray(array_values(array_unique($connectionIds)));
        }
        $scope = $mappingIds === null ? '' : ' WHERE id IN (SELECT value FROM json_each(:mapping_ids))';
        /* sql-identifier: the scope is one of two literals */
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT connection_id FROM tag_mappings' . $scope . ' ORDER BY connection_id',
            $mappingIds === null ? [] : [':mapping_ids' => [Json::encodeValue(array_values($mappingIds)) ?? '[]', SQLITE3_TEXT]],
            'connections to read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['connection_id'] ?? null), $rows->getValue());
        if ($connectionIds !== null) {
            $ids = array_values(array_intersect($ids, $connectionIds));
        }

        return Result::successWithArray($ids);
    }
}
