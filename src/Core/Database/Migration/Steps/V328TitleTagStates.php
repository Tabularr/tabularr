<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * A tag of a title is on or off with its last change, each link keeps what it confirmed and the
 * send it owes, and the owners and the queue of sends go. See docs/TITLE_TAG_SYNC.md "A tag's
 * state".
 *
 * `media_title_tags` held one row for each title, tag, and source: a person (`manual`), an Auto
 * Tagging rule (`rule`), or a link (`integration`), and a title carried a tag while any source
 * held it. The step folds those rows into one row for each title and tag, with the source that
 * stands for the change: a person when a manual row exists, else the rule of the oldest rule row,
 * else the connection of the oldest link row, and the oldest row's time as the time of the
 * change. So every title keeps exactly the tags it had, and no row a person made is lost.
 *
 * Each link gets a record in `tag_mapping_titles` of every title whose satellite row holds the
 * link's tag, with `confirmed` unknown, because the satellite columns held Plex's sends as done,
 * and each queued send of `tag_owed_pushes` becomes its link's send there, a send a connection
 * refused staying refused. `tag_connection_items` starts with every item the satellite rows
 * name, unread, so the first read of each connection after the update records what it holds and
 * changes no title, while a link made after the update reads as a new link.
 *
 * `tag_owed_pushes` and `tag_mapping_split_artists` go, because the link records hold the sends
 * and a change is now read against what Lidarr last confirmed. One transaction covers it all, so
 * a failure changes nothing, and a second run finds the new shape and changes nothing.
 */
final class V328TitleTagStates implements MigrationStep
{
    /** The send state of a queued send, by its attempts: a refused send and a copy's send stay as they were. */
    private const string SEND_STATE = "CASE WHEN owed.attempts >= :copy THEN 'copy'
        WHEN owed.attempts >= :refused THEN 'refused' ELSE 'waiting' END";

    /** The attempts at or above which the queue held a send as refused, five attempts and one. */
    private const int REFUSED_ATTEMPTS = 6;

    /** The attempts at or above which the queue held the send of a copy, which sends nothing. */
    private const int COPY_ATTEMPTS = 7;

    /**
     * A record with `confirmed` unknown for each link and title whose satellite row holds the
     * link's tag: a media server's label of the link's name, matched without letter case, or the
     * name the label catalog holds under the link's key, and a Servarr tag of the link's number,
     * or of the number the tag catalog holds under a link keyed by a name.
     *
     * A media server's links first list every spelling they match, so the labels of each title
     * are read once for all the links of its connection, because reading them once for each link
     * took minutes on a server with hundreds of links.
     */
    private const array HELD_PAIRS = [
        'DROP TABLE IF EXISTS temp.v328_link_labels',
        'CREATE TEMP TABLE v328_link_labels (connection_id INTEGER NOT NULL, label TEXT NOT NULL, mapping_id INTEGER NOT NULL,
            PRIMARY KEY (connection_id, label, mapping_id)) WITHOUT ROWID',
        "INSERT OR IGNORE INTO temp.v328_link_labels (connection_id, label, mapping_id)
         SELECT m.connection_id, lower(m.remote_key), m.id
           FROM tag_mappings m JOIN connections c ON c.id = m.connection_id AND c.type IN ('plex', 'jellyfin', 'emby')
         UNION ALL
         SELECT m.connection_id, lower(ml.name), m.id
           FROM tag_mappings m JOIN connections c ON c.id = m.connection_id AND c.type IN ('plex', 'jellyfin', 'emby')
           JOIN mediaserver_labels ml ON ml.connection_id = m.connection_id AND ml.remote_tag_id = m.remote_key",
        "INSERT OR IGNORE INTO tag_mapping_titles (mapping_id, media_title_id, confirmed)
         SELECT DISTINCT v.mapping_id, s.media_title_id, NULL
           FROM mediaserver_titles s
           JOIN media_titles mt ON mt.id = s.media_title_id
           CROSS JOIN json_each(CASE WHEN json_valid(s.labels_json) THEN s.labels_json ELSE '[]' END) j
           JOIN temp.v328_link_labels v ON v.connection_id = s.connection_id AND v.label = lower(CAST(j.value AS TEXT))",
        'DROP TABLE temp.v328_link_labels',
        "INSERT OR IGNORE INTO tag_mapping_titles (mapping_id, media_title_id, confirmed)
         SELECT DISTINCT m.id, s.media_title_id, NULL
           FROM tag_mappings m
           JOIN connections c ON c.id = m.connection_id AND c.type IN ('sonarr', 'radarr', 'lidarr')
           JOIN mediamanager_titles s ON s.connection_id = m.connection_id
           JOIN media_titles mt ON mt.id = s.media_title_id
           CROSS JOIN json_each(CASE WHEN json_valid(s.tags_json) THEN s.tags_json ELSE '[]' END) j
          WHERE CAST(j.value AS TEXT) = m.remote_key
             OR CAST(j.value AS TEXT) IN (SELECT st.remote_tag_id FROM mediamanager_tags st
                                           WHERE st.connection_id = m.connection_id
                                             AND m.remote_key LIKE 'name:%' AND lower(st.name) = lower(substr(m.remote_key, 6)))",
    ];

    public function targetVersion(): int
    {
        return 328;
    }

    public function describe(): string
    {
        return 'Keeping one on or off state for each tag of a title, and what each connection confirmed';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin the tag state transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->applyInTransaction($db, $ddl);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the tag states: ' . $error)->withCategory($category);
        }
        if ($done->getValue()['folded']) {
            $logger->info(sprintf(
                'Each tag of a title is one state now: %s became %s on titles, %s moved to the links, and the first read of each connection will cover %s.',
                CountFormatter::withNoun($done->getValue()['owners'], 'tag assignment', 'tag assignments'),
                CountFormatter::withNoun($done->getValue()['states'], 'tag', 'tags'),
                CountFormatter::withNoun($done->getValue()['sends'], 'queued send', 'queued sends'),
                CountFormatter::withNoun($done->getValue()['items'], 'item', 'items'),
            ), $category);
        }

        return Result::success('Each tag of a title is one on or off state.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<array{folded: bool, owners: int, states: int, sends: int, items: int}> */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (CurrentSchema::titleTagStateStatements() as $sql) {
            /* sql-identifier: titleTagStateStatements() returns only literal DDL */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the tag state tables: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        if ($ddl->columnExists('media_title_tags', 'changed_at')) {
            return Result::successWithArray(['folded' => false, 'owners' => 0, 'states' => 0, 'sends' => 0, 'items' => 0]);
        }

        $owners = (int) $db->querySingle('SELECT COUNT(*) FROM media_title_tags');
        $steps = [
            'ALTER TABLE media_title_tags RENAME TO media_title_tag_owners',
            CurrentSchema::MEDIA_TITLE_TAGS_DDL,
            // One row for each title and tag. The source that stands for the change is a person's
            // row first, then the oldest rule row, then the oldest link row, and its time is the
            // oldest row's of the title and tag.
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, via_connection_id, changed_at)
             SELECT media_title_id, tag_id,
                    CASE source_kind WHEN 'manual' THEN 'person' WHEN 'rule' THEN 'rule' ELSE 'connection' END,
                    CASE source_kind
                        WHEN 'manual' THEN COALESCE(CAST(assigned_by_user_id AS TEXT), '')
                        WHEN 'rule' THEN source_key
                        ELSE COALESCE((SELECT CAST(m.connection_id AS TEXT) FROM tag_mappings m
                                        WHERE 'mapping:' || m.id = ranked.source_key), '')
                    END,
                    NULL, first_at
               FROM (SELECT o.*, ROW_NUMBER() OVER (
                                 PARTITION BY o.media_title_id, o.tag_id
                                 ORDER BY CASE o.source_kind WHEN 'manual' THEN 0 WHEN 'rule' THEN 1 ELSE 2 END,
                                          o.created_at, o.rowid) AS pick,
                            MIN(o.created_at) OVER (PARTITION BY o.media_title_id, o.tag_id) AS first_at
                       FROM media_title_tag_owners o) ranked
              WHERE pick = 1",
            'DROP TABLE media_title_tag_owners',
            ...CurrentSchema::MEDIA_TITLE_TAGS_INDEXES,
        ];
        foreach ($steps as $sql) {
            /* sql-identifier: every statement is a literal of this class or CurrentSchema */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not fold the tag owners into tag states: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        $states = (int) $db->querySingle('SELECT COUNT(*) FROM media_title_tags');

        foreach (self::HELD_PAIRS as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not record what each link held: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        $sends = 0;
        if ((int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'tag_owed_pushes'") === 1) {
            $moved = $db->prepare(
                'INSERT INTO tag_mapping_titles
                    (mapping_id, media_title_id, confirmed, send_operation, send_state, attempts, last_error, available_at)
                 SELECT owed.mapping_id, owed.media_title_id, NULL, owed.operation, ' . self::SEND_STATE . ',
                        MIN(owed.attempts, :refused - 1), owed.last_error, owed.available_at
                   FROM tag_owed_pushes owed
                   JOIN tag_mappings m ON m.id = owed.mapping_id
                   JOIN media_titles mt ON mt.id = owed.media_title_id
                  WHERE true
                 ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET
                     send_operation = excluded.send_operation, send_state = excluded.send_state, attempts = excluded.attempts,
                     last_error = excluded.last_error, available_at = excluded.available_at',
            );
            if ($moved === false) {
                return Result::databaseFailure('Could not read the queued tag sends: ' . $db->lastErrorMsg())->withCategory($category);
            }
            $moved->bindValue(':copy', self::COPY_ATTEMPTS, SQLITE3_INTEGER);
            $moved->bindValue(':refused', self::REFUSED_ATTEMPTS, SQLITE3_INTEGER);
            if ($moved->execute() === false) {
                return Result::databaseFailure('Could not move the queued tag sends: ' . $db->lastErrorMsg())->withCategory($category);
            }
            $sends = $db->changes();
        }

        $items = $db->prepare(
            "INSERT OR IGNORE INTO tag_connection_items (connection_id, media_title_id, remote_item_id, tags_read_at)
             SELECT s.connection_id, s.media_title_id, s.remote_id, NULL
               FROM mediaserver_titles s JOIN media_titles mt ON mt.id = s.media_title_id
              WHERE s.remote_id IS NOT NULL AND s.remote_id <> ''
             UNION ALL
             SELECT s.connection_id, s.media_title_id,
                    CASE WHEN s.service = 'lidarr' THEN s.artist_remote_id ELSE s.remote_id END, NULL
               FROM mediamanager_titles s JOIN media_titles mt ON mt.id = s.media_title_id
              WHERE COALESCE(CASE WHEN s.service = 'lidarr' THEN s.artist_remote_id ELSE s.remote_id END, '') <> ''",
        );
        if ($items === false || $items->execute() === false) {
            return Result::databaseFailure('Could not list the connection items: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $itemCount = (int) $db->querySingle('SELECT COUNT(*) FROM tag_connection_items');

        foreach (['DROP TABLE IF EXISTS tag_owed_pushes', 'DROP TABLE IF EXISTS tag_mapping_split_artists'] as $sql) {
            /* sql-identifier: both statements are literals of this class */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not drop the tag queue: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::successWithArray(['folded' => true, 'owners' => $owners, 'states' => $states, 'sends' => $sends, 'items' => $itemCount]);
    }
}
