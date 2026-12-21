<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Config\SettingsRegistry;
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

/**
 * The one authority that changes a tag on a title. See docs/TITLE_TAG_SYNC.md "A tag's state".
 *
 * A tag is on for a title while `media_title_tags` holds the pair, and off while it does not;
 * `title_tag_removals` holds the last removal of a tag that was on. Every change, whoever makes it,
 * goes through {@see apply()}, which in one transaction writes the state, the history in
 * `runtime.title_tag_changes`, the Auto Tagging rule exclusions a removal makes, and the sends each
 * link then owes, which {@see TitleTagSends::owe()} works out. A guard test keeps every other class
 * from writing those tables.
 *
 * A change that agrees with the state is no change: turning on a tag that is on keeps its last
 * change. A removal read from a connection loses a conflict when another side turned the tag on
 * after that connection's previous read of the pair, because both changed it between two syncs and
 * the addition wins (decision 1 C of the redesign). Its history row names the change it lost to, and
 * the comparison then sends the tag back to that connection. An addition read from a connection
 * always applies, and names the removal it overrode when that removal came after the read.
 *
 * A removal by a person or a connection keeps every Auto Tagging rule that gives the tag off that
 * title, so a removal made here or in a server stays removed (decision 3 A).
 */
final class TitleTagChanges
{
    /** The rows one batch of changes holds before the set statements read it. */
    private const array SETUP = [
        'DROP TABLE IF EXISTS temp.tag_changes_in',
        'CREATE TEMP TABLE tag_changes_in (
            seq INTEGER PRIMARY KEY,
            media_title_id INTEGER NOT NULL,
            tag_id INTEGER NOT NULL,
            turn_on INTEGER NOT NULL,
            source_kind TEXT NOT NULL,
            source_key TEXT NOT NULL,
            via_connection_id INTEGER,
            since_read TEXT,
            effect TEXT,
            conflict_with INTEGER)',
        'CREATE INDEX temp.idx_tag_changes_in_pair ON tag_changes_in(media_title_id, tag_id)',
    ];

    private const string TEARDOWN = 'DROP TABLE IF EXISTS temp.tag_changes_in';

    /** How long the history keeps a change that is not the latest of its title and tag. */
    private const string HISTORY_KEPT = '-1 year';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagSends $sends,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Applies a batch of changes in one transaction, and the sends they make owed. Of two changes
     * of one title and tag in the batch the later one counts.
     *
     * @param list<TitleTagChange> $changes
     * @return Result<TitleTagChangeOutcome>
     */
    public function apply(array $changes): Result
    {
        $changes = array_values(array_filter(
            $changes,
            static fn(TitleTagChange $change): bool => $change->mediaTitleId > 0 && $change->tagId > 0,
        ));
        if ($changes === []) {
            return Result::successWithObject(new TitleTagChangeOutcome(), 'No tag changed.', LogLevel::Debug);
        }

        $outcome = $this->mediaWriteTransaction->run(fn(): Result => $this->applyInTransaction($changes))
            ?? Result::databaseFailure('The tag change transaction failed.');
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::class));
        }

        return $outcome;
    }

    /**
     * {@see apply()} inside the caller's transaction, for a read or a send that records what a
     * connection holds in the same transaction.
     *
     * @param list<TitleTagChange> $changes
     * @return Result<TitleTagChangeOutcome>
     */
    public function applyInTransaction(array $changes): Result
    {
        if ($changes === []) {
            return Result::successWithObject(new TitleTagChangeOutcome(), 'No tag changed.', LogLevel::Debug);
        }
        foreach (self::SETUP as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $made = $this->runner->execute($sql, [], 'tag change setup', LogCategory::forClass(self::class));
            if ($made->isFailure()) {
                return $made;
            }
        }

        $loaded = $this->load($changes);
        if ($loaded->isFailure()) {
            return $loaded;
        }
        $now = DbClock::now();
        $steps = [
            // Of two changes of one pair, the later one counts.
            ['DELETE FROM temp.tag_changes_in WHERE seq NOT IN (SELECT MAX(seq) FROM temp.tag_changes_in GROUP BY media_title_id, tag_id)', []],
            // A title purged or a tag deleted since the change was asked for takes no change, as a
            // selection a page held from before the purge names titles that are gone.
            [
                'DELETE FROM temp.tag_changes_in
                  WHERE NOT EXISTS (SELECT 1 FROM media_titles mt WHERE mt.id = tag_changes_in.media_title_id)
                     OR NOT EXISTS (SELECT 1 FROM tags t WHERE t.id = tag_changes_in.tag_id)',
                [],
            ],
            // An addition applies when the tag is off. One read from a connection names the removal it
            // overrode when that removal came after the connection's previous read of the pair.
            [
                "UPDATE temp.tag_changes_in
                    SET effect = 'applied',
                        conflict_with = CASE WHEN source_kind = 'connection' AND since_read IS NOT NULL
                                              AND EXISTS (SELECT 1 FROM title_tag_removals r
                                                           WHERE r.media_title_id = tag_changes_in.media_title_id
                                                             AND r.tag_id = tag_changes_in.tag_id
                                                             AND r.changed_at > tag_changes_in.since_read
                                                             AND NOT (r.source_kind = 'connection' AND r.source_key = tag_changes_in.source_key))
                                             THEN (SELECT MAX(h.id) FROM runtime.title_tag_changes h
                                                    WHERE h.media_title_id = tag_changes_in.media_title_id
                                                      AND h.tag_id = tag_changes_in.tag_id AND h.change_kind = 'removed')
                                        END
                  WHERE turn_on = 1
                    AND NOT EXISTS (SELECT 1 FROM media_title_tags t
                                     WHERE t.media_title_id = tag_changes_in.media_title_id AND t.tag_id = tag_changes_in.tag_id)",
                [],
            ],
            // A removal read from a connection loses to an addition another side made after the
            // connection's previous read of the pair, and changes nothing.
            [
                "UPDATE temp.tag_changes_in
                    SET effect = 'lost',
                        conflict_with = (SELECT MAX(h.id) FROM runtime.title_tag_changes h
                                          WHERE h.media_title_id = tag_changes_in.media_title_id
                                            AND h.tag_id = tag_changes_in.tag_id AND h.change_kind = 'added')
                  WHERE turn_on = 0 AND source_kind = 'connection' AND since_read IS NOT NULL
                    AND EXISTS (SELECT 1 FROM media_title_tags t
                                 WHERE t.media_title_id = tag_changes_in.media_title_id AND t.tag_id = tag_changes_in.tag_id
                                   AND t.changed_at > tag_changes_in.since_read
                                   AND NOT (t.source_kind = 'connection' AND t.source_key = tag_changes_in.source_key))",
                [],
            ],
            [
                "UPDATE temp.tag_changes_in SET effect = 'applied'
                  WHERE turn_on = 0 AND effect IS NULL
                    AND EXISTS (SELECT 1 FROM media_title_tags t
                                 WHERE t.media_title_id = tag_changes_in.media_title_id AND t.tag_id = tag_changes_in.tag_id)",
                [],
            ],
            [
                "DELETE FROM title_tag_removals
                  WHERE (media_title_id, tag_id) IN (SELECT media_title_id, tag_id FROM temp.tag_changes_in
                                                      WHERE effect = 'applied' AND turn_on = 1)",
                [],
            ],
            [
                "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, via_connection_id, changed_at)
                 SELECT media_title_id, tag_id, source_kind, source_key, via_connection_id, :now
                   FROM temp.tag_changes_in WHERE effect = 'applied' AND turn_on = 1",
                [':now' => [$now, SQLITE3_TEXT]],
            ],
            [
                "DELETE FROM media_title_tags
                  WHERE (media_title_id, tag_id) IN (SELECT media_title_id, tag_id FROM temp.tag_changes_in
                                                      WHERE effect = 'applied' AND turn_on = 0)",
                [],
            ],
            [
                "INSERT INTO title_tag_removals (media_title_id, tag_id, source_kind, source_key, via_connection_id, changed_at)
                 SELECT media_title_id, tag_id, source_kind, source_key, via_connection_id, :now
                   FROM temp.tag_changes_in WHERE effect = 'applied' AND turn_on = 0
                 ON CONFLICT (media_title_id, tag_id) DO UPDATE SET
                     source_kind = excluded.source_kind, source_key = excluded.source_key,
                     via_connection_id = excluded.via_connection_id, changed_at = excluded.changed_at",
                [':now' => [$now, SQLITE3_TEXT]],
            ],
            [
                "INSERT INTO runtime.title_tag_changes
                    (media_title_id, tag_id, change_kind, source_kind, source_key, via_connection_id, conflict_with, at)
                 SELECT media_title_id, tag_id, CASE WHEN turn_on = 1 THEN 'added' ELSE 'removed' END,
                        source_kind, source_key, via_connection_id, conflict_with, :now
                   FROM temp.tag_changes_in WHERE effect IN ('applied', 'lost') ORDER BY seq",
                [':now' => [$now, SQLITE3_TEXT]],
            ],
            // A removal by a person or a connection keeps every rule that gives the tag off the title.
            [
                "INSERT INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, reason, created_at)
                 SELECT DISTINCT d.id, c.media_title_id, 'exclusion', 'excl:' || d.id || ':' || c.media_title_id, :reason, :now
                   FROM temp.tag_changes_in c
                   JOIN tag_definition_tags dt ON dt.tag_id = c.tag_id
                   JOIN tag_definitions d ON d.id = dt.definition_id AND d.kind = 'rule'
                  WHERE c.effect = 'applied' AND c.turn_on = 0 AND c.source_kind IN ('person', 'connection')
                 ON CONFLICT (dedupe_key) DO NOTHING",
                [':reason' => ['The tag was removed from this title.', SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT]],
            ],
        ];
        foreach ($steps as [$sql, $bindings]) {
            /* sql-identifier: every statement is a literal of this class */
            $ran = $this->runner->execute($sql, $bindings, 'apply tag changes', LogCategory::forClass(self::class));
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        $counted = $this->runner->fetchAll(
            "SELECT media_title_id, tag_id, turn_on, effect FROM temp.tag_changes_in WHERE effect IS NOT NULL",
            [],
            'applied tag changes',
            LogCategory::forClass(self::class),
        );
        if ($counted->isFailure()) {
            return $counted;
        }
        $added = 0;
        $removed = 0;
        $lost = 0;
        $titles = [];
        $pairs = [];
        foreach ($counted->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $tagId = RowCast::int($row['tag_id'] ?? null);
            if (RowCast::string($row['effect'] ?? null) === 'lost') {
                $lost++;
                // A lost removal still owes the connection the tag back.
                $pairs[] = [$titleId, $tagId];
                continue;
            }
            RowCast::bool($row['turn_on'] ?? null) ? $added++ : $removed++;
            $titles[$titleId] = $titleId;
            $pairs[] = [$titleId, $tagId];
        }

        $owed = $this->sends->owe($pairs);
        if ($owed->isFailure()) {
            return $owed;
        }
        $dropped = $this->runner->execute(self::TEARDOWN, [], 'tag change teardown', LogCategory::forClass(self::class));
        if ($dropped->isFailure()) {
            return $dropped;
        }

        $outcome = new TitleTagChangeOutcome($added, $removed, $lost, array_values($titles));

        return Result::successWithObject(
            $outcome,
            sprintf('%s turned on and %s off.', CountFormatter::withNoun($added, 'tag', 'tags'), CountFormatter::format($removed))
                . ($lost > 0 ? sprintf(' %s read from a connection lost to a later addition.', CountFormatter::withNoun($lost, 'removal', 'removals')) : ''),
            $outcome->changed() === 0 ? LogLevel::Debug : LogLevel::Verbose,
        );
    }

    /**
     * Deletes the history older than a year, keeping the latest change of each title and tag.
     *
     * @return Result<int>
     */
    public function pruneHistory(): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.title_tag_changes
              WHERE at < datetime(:now, :kept)
                AND id NOT IN (SELECT MAX(id) FROM runtime.title_tag_changes GROUP BY media_title_id, tag_id)',
            [':now' => [DbClock::now(), SQLITE3_TEXT], ':kept' => [self::HISTORY_KEPT, SQLITE3_TEXT]],
            'prune the tag history',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets a tag: its states, its removals, its history, and every link record of it, when a
     * person deletes the tag here. The caller holds the transaction.
     *
     * @return Result<int>
     */
    public function forgetTag(int $tagId): Result
    {
        foreach ([
            'DELETE FROM media_title_tags WHERE tag_id = :tag_id',
            'DELETE FROM title_tag_removals WHERE tag_id = :tag_id',
            'DELETE FROM runtime.title_tag_changes WHERE tag_id = :tag_id',
            'DELETE FROM tag_mapping_titles WHERE mapping_id IN (SELECT id FROM tag_mappings WHERE tag_id = :tag_id)',
        ] as $sql) {
            /* sql-identifier: every statement is a literal of this list */
            $deleted = $this->runner->execute($sql, [':tag_id' => [$tagId, SQLITE3_INTEGER]], 'forget a tag', LogCategory::forClass(self::class));
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        return Result::successWithInt(1, 'The tag is forgotten.', LogLevel::Debug);
    }

    /**
     * Forgets titles a person purged: their states, removals, history, and link and item records.
     * The caller holds the transaction and deletes the titles after.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function forgetTitles(array $titleIds): Result
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($titleIds)), SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $json = Json::encodeValue($chunk) ?? '[]';
            foreach ([
                'DELETE FROM media_title_tags WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
                'DELETE FROM title_tag_removals WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
                'DELETE FROM runtime.title_tag_changes WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
                'DELETE FROM tag_mapping_titles WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
                'DELETE FROM tag_connection_items WHERE media_title_id IN (SELECT value FROM json_each(:ids))',
            ] as $sql) {
                /* sql-identifier: every statement is a literal of this list */
                $ran = $this->runner->execute($sql, [':ids' => [$json, SQLITE3_TEXT]], 'forget titles', LogCategory::forClass(self::class));
                if ($ran->isFailure()) {
                    return $ran;
                }
                $deleted += $ran->getValue();
            }
        }

        return Result::successWithInt($deleted, 'The titles’ tag records are forgotten.', LogLevel::Debug);
    }

    /**
     * @param list<TitleTagChange> $changes
     * @return Result<int>
     */
    private function load(array $changes): Result
    {
        $loaded = 0;
        foreach (array_chunk($changes, SettingsRegistry::TITLE_TAG_OWED_PUSH_INSERT_ROWS) as $chunkIndex => $chunk) {
            $tuples = [];
            $bindings = [];
            foreach ($chunk as $index => $change) {
                $seq = $chunkIndex * SettingsRegistry::TITLE_TAG_OWED_PUSH_INSERT_ROWS + $index;
                $tuples[] = sprintf('(%d, :t%d, :g%d, :o%d, :k%d, :s%d, :v%d, :r%d)', $seq, $index, $index, $index, $index, $index, $index, $index);
                $bindings[':t' . $index] = [$change->mediaTitleId, SQLITE3_INTEGER];
                $bindings[':g' . $index] = [$change->tagId, SQLITE3_INTEGER];
                $bindings[':o' . $index] = [$change->on ? 1 : 0, SQLITE3_INTEGER];
                $bindings[':k' . $index] = [$change->source->kind->value, SQLITE3_TEXT];
                $bindings[':s' . $index] = [$change->source->key, SQLITE3_TEXT];
                $bindings[':v' . $index] = $change->source->viaConnectionId === null ? [null, SQLITE3_NULL] : [$change->source->viaConnectionId, SQLITE3_INTEGER];
                $bindings[':r' . $index] = $change->sinceRead === null ? [null, SQLITE3_NULL] : [$change->sinceRead, SQLITE3_TEXT];
            }
            /* sql-identifier: a run of numbered tuples of named placeholders, every value bound */
            $inserted = $this->runner->execute(
                'INSERT INTO temp.tag_changes_in (seq, media_title_id, tag_id, turn_on, source_kind, source_key, via_connection_id, since_read)
                 VALUES ' . implode(', ', $tuples),
                $bindings,
                'load tag changes',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $loaded += $inserted->getValue();
        }

        return Result::successWithInt($loaded);
    }
}
