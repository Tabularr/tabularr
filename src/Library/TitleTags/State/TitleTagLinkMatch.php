<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;

/**
 * Which items of one connection hold the tag of each of its links, as the satellite rows say.
 *
 * The satellite columns, `mediaserver_titles.labels_json` and `mediamanager_titles.tags_json`, hold
 * what the last read or answer said each item carries, because only a read and an answer write
 * them. This class fills three temporary tables on the connection that {@see TitleTagReads} and
 * {@see TitleTagSends} read in the same transaction:
 *
 * | Table | One row per |
 * |---|---|
 * | `temp.link_values` | link and value that names the link's remote tag: the key, and for a Servarr link keyed by a name the tag id of that name, for a media server link every spelling of the label |
 * | `temp.link_items` | title and item of the connection in the scope: one per library section for a media server, the series or movie for Sonarr and Radarr, and the artist for a Lidarr album |
 * | `temp.link_item_held` | link, title, and item whose satellite row holds the link's tag |
 *
 * A media server row that names no kind of title takes no tag, so it is no item.
 */
final class TitleTagLinkMatch
{
    private const array DROPS = [
        'DROP TABLE IF EXISTS temp.link_values',
        'DROP TABLE IF EXISTS temp.link_items',
        'DROP TABLE IF EXISTS temp.link_item_held',
        'DROP TABLE IF EXISTS temp.link_scope',
    ];

    private const array TABLES = [
        'CREATE TEMP TABLE link_values (value TEXT NOT NULL, mapping_id INTEGER NOT NULL, PRIMARY KEY (value, mapping_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE link_items (media_title_id INTEGER NOT NULL, remote_item_id TEXT NOT NULL,
            PRIMARY KEY (media_title_id, remote_item_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE link_item_held (mapping_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, remote_item_id TEXT NOT NULL,
            PRIMARY KEY (mapping_id, media_title_id, remote_item_id)) WITHOUT ROWID',
        'CREATE TEMP TABLE link_scope (media_title_id INTEGER PRIMARY KEY)',
    ];

    /**
     * A Servarr link's key, and for a link keyed by a name the tag id its catalog holds under that
     * name. A key that is a tag number is never matched as a name.
     */
    private const string VALUES_MEDIA_MANAGER = "INSERT OR IGNORE INTO temp.link_values (value, mapping_id)
        SELECT m.remote_key, m.id FROM tag_mappings m WHERE m.id IN (SELECT value FROM json_each(:mapping_ids))
        UNION ALL
        SELECT st.remote_tag_id, m.id FROM tag_mappings m
          JOIN mediamanager_tags st ON st.connection_id = :connection_id
           AND NOT (m.remote_key <> '' AND m.remote_key NOT GLOB '*[^0-9]*')
           AND UNICODE_LOWER(st.name) = UNICODE_LOWER(CASE WHEN m.remote_key LIKE 'name:%' THEN substr(m.remote_key, 6) ELSE m.remote_key END)
         WHERE m.id IN (SELECT value FROM json_each(:mapping_ids))";

    /**
     * Whether a connection's items are artists, as Lidarr's are: its rows name the artist of each
     * album, which Lidarr tags, so a row of it with no artist has no item.
     *
     * @return Result<bool>
     */
    public static function tagsArtists(SqliteStatementRunner $runner, int $connectionId): Result
    {
        return $runner->exists(
            'SELECT 1 FROM mediamanager_titles WHERE connection_id = :connection_id AND artist_remote_id IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'a connection that tags artists',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Fills the three tables for the links `$mappingIds` of one connection, over the titles
     * `$titleIds`, or every title the connection has when it is null.
     *
     * @param list<int> $mappingIds
     * @param list<int>|null $titleIds
     * @return Result<int> the items in the scope
     */
    public static function build(SqliteStatementRunner $runner, int $connectionId, bool $mediaServer, array $mappingIds, ?array $titleIds): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach ([...self::DROPS, ...self::TABLES] as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $made = $runner->execute($sql, [], 'link match setup', $category);
            if ($made->isFailure()) {
                return $made;
            }
        }
        $mappingJson = Json::encodeValue(array_values($mappingIds)) ?? '[]';
        $connection = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];

        if ($mediaServer) {
            $matches = TitleTagRemoteMatchesFactory::create($runner);
            $links = $runner->fetchAll(
                'SELECT id, remote_key FROM tag_mappings WHERE id IN (SELECT value FROM json_each(:mapping_ids))',
                [':mapping_ids' => [$mappingJson, SQLITE3_TEXT]],
                'link keys',
                $category,
            );
            if ($links->isFailure()) {
                return $links;
            }
            foreach ($links->getValue() as $link) {
                $values = $matches->values($connectionId, true, RowCast::string($link['remote_key'] ?? null));
                if ($values->isFailure()) {
                    return $values;
                }
                $inserted = $runner->execute(
                    'INSERT OR IGNORE INTO temp.link_values (value, mapping_id) SELECT value, :mapping_id FROM json_each(:values)',
                    [
                        ':mapping_id' => [RowCast::int($link['id'] ?? null), SQLITE3_INTEGER],
                        ':values' => [Json::encodeValue($values->getValue()) ?? '[]', SQLITE3_TEXT],
                    ],
                    'link label spellings',
                    $category,
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
            }
        } else {
            $inserted = $runner->execute(self::VALUES_MEDIA_MANAGER, [...$connection, ':mapping_ids' => [$mappingJson, SQLITE3_TEXT]], 'link tag IDs', $category);
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        if ($titleIds !== null) {
            $scoped = $runner->execute(
                'INSERT OR IGNORE INTO temp.link_scope (media_title_id) SELECT value FROM json_each(:ids)',
                [':ids' => [Json::encodeValue(array_values($titleIds)) ?? '[]', SQLITE3_TEXT]],
                'link match scope',
                $category,
            );
            if ($scoped->isFailure()) {
                return $scoped;
            }
        }
        $scope = $titleIds === null ? '' : ' AND s.media_title_id IN (SELECT media_title_id FROM temp.link_scope)';
        $artists = $mediaServer ? Result::successWithBool(false) : self::tagsArtists($runner, $connectionId);
        if ($artists->isFailure()) {
            return $artists;
        }
        [$table, $item, $column, $labeled] = $mediaServer
            ? ['mediaserver_titles', 's.remote_id', 'labels_json', ' AND ' . TitleTagMappingScopeSql::takesLabels('s')]
            : ['mediamanager_titles', $artists->getValue() ? 's.artist_remote_id' : 's.remote_id', 'tags_json', ''];

        /* sql-identifier: the table, item, and test are literals chosen above */
        $items = $runner->execute(
            "INSERT OR IGNORE INTO temp.link_items (media_title_id, remote_item_id)
             SELECT s.media_title_id, {$item} FROM {$table} s
              WHERE s.connection_id = :connection_id AND s.media_title_id IS NOT NULL
                AND COALESCE({$item}, '') <> ''{$labeled}{$scope}",
            $connection,
            'link items',
            $category,
        );
        if ($items->isFailure()) {
            return $items;
        }
        /* sql-identifier: the table, item, column, and test are literals chosen above */
        $held = $runner->execute(
            "INSERT OR IGNORE INTO temp.link_item_held (mapping_id, media_title_id, remote_item_id)
             SELECT v.mapping_id, s.media_title_id, {$item}
               FROM {$table} s
               CROSS JOIN json_each(COALESCE(s.{$column}, '[]')) j
               CROSS JOIN temp.link_values v ON v.value = CAST(j.value AS TEXT)
              WHERE s.connection_id = :connection_id AND s.media_title_id IS NOT NULL
                AND COALESCE({$item}, '') <> ''{$labeled}{$scope}",
            $connection,
            'items holding each link tag',
            $category,
        );
        if ($held->isFailure()) {
            return $held;
        }

        return Result::successWithInt($items->getValue(), 'Link items matched.', LogLevel::Debug);
    }

    /**
     * Drops the tables, which the caller does once it has read them.
     *
     * @return Result<int>
     */
    public static function drop(SqliteStatementRunner $runner): Result
    {
        foreach (self::DROPS as $sql) {
            /* sql-identifier: every statement is a literal of this class */
            $dropped = $runner->execute($sql, [], 'link match teardown', LogCategory::forClass(self::class));
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithInt(0);
    }
}
