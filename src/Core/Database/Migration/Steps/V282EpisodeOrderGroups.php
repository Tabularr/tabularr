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

/**
 * v281 to v282: each series' group of Metadata Matches' Episode Matching area is stored in
 * `cache_episode_order_groups`, so a page counts and lists a group through an index instead of
 * sorting every series of the library into its group, which took seconds on every page while a
 * scan wrote to the database. See {@see CurrentSchema::episodeOrderGroupStatements()}.
 *
 * The step creates the table and the triggers that mark a series as owed a new grouping, and
 * fills the table with the group of every series, in one transaction, so a failure changes
 * nothing. It sorts the series with the grouping statement as it was when the step shipped,
 * which is copied below rather than read from `EpisodeOrderGrouping`, so the step does the same
 * work whatever later versions change. A later change to the grouping rules marks every series
 * as owed in a step of its own. A series with no file is stored with no group. The mark on
 * `media_files` is set to the newest file, because every file up to it was read here.
 */
final class V282EpisodeOrderGroups implements MigrationStep
{
    /** The grouping statement of v282, with the provider types and the title kind bound by name. */
    private const string GROUPED = <<<'SQL'
        SELECT mt.id, mt.title, mt.release_year, mt.title_path, d.status,
        p.connection_id, p.episode_order, p.episode_order_name, p.episode_order_request, p.episode_order_fell_back, p.episodes_fit, p.episodes_at_number, p.episodes_at_another, p.episodes_without_match, p.episodes_to_review,
        p.newest_episode_fits, p.episode_lists_fetched_at, p.provider_id AS tmdb_provider_id, p.episodes_fetched_at,
        v.episode_order AS tvdb_order, v.episode_order_name AS tvdb_order_name, v.provider_id AS tvdb_provider_id, v.episodes_fit AS tvdb_fit,
        v.episodes_at_number AS tvdb_at_number, v.episodes_at_another AS tvdb_at_another, v.episodes_without_match AS tvdb_without_match, v.episodes_to_review AS tvdb_to_review, v.order_randomized AS tvdb_randomized,
        COALESCE(p.failure, p.episodes_failure) AS fetch_failure, c.not_on_provider_at,
        ms.remote_episode_order, ms.remote_episode_order_name, ms.remote_episode_orders_json, ms.service AS server_service,
        CASE
        WHEN c.episode_orders_hidden_at IS NOT NULL THEN 'hidden'
        WHEN p.episodes_fetched_at IS NULL AND c.not_on_provider_at IS NOT NULL THEN 'not'
        WHEN p.id IS NULL THEN 'unmatched'
        WHEN p.episodes_fetched_at IS NULL THEN 'unfetched'
        WHEN NOT EXISTS (SELECT 1 FROM metadataprovider_entries e WHERE e.media_title_id = mt.id AND e.connection_id = p.connection_id) THEN 'not'
        WHEN p.episodes_fit IS NULL THEN 'uncounted'
        WHEN (p.episode_order = 'aired' AND p.episodes_fit = 1)
        OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE o.media_title_id = mt.id AND o.service = :tmdb AND o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0 AND ((o.episode_order = 'aired' AND o.order_id = '') OR o.order_id = ms.episode_order_group)) THEN 'fits'
        WHEN p.episodes_fit = 1 OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE o.media_title_id = mt.id AND o.service = :tmdb AND o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0) THEN 'switch'
        WHEN d.status = 'ended' AND ms.id IS NOT NULL AND EXISTS (SELECT 1 FROM connections c WHERE c.id = ms.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL AND c.episodes_unread_since IS NULL) AND v.episodes_fit = 1 AND wrong.media_title_id IS NULL
        AND NOT EXISTS (SELECT 1 FROM mediaserver_titles x WHERE x.media_title_id = mt.id AND x.remote_episode_order LIKE 'tmdb%' AND +x.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL))
        AND EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries se ON se.media_entry_id = me.id AND se.connection_id = ms.connection_id AND +se.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL)
        WHERE me.media_title_id = mt.id AND (se.tmdb_id IS NOT NULL OR se.tvdb_id IS NOT NULL)) THEN 'ended'
        ELSE 'needs'
        END AS grp
        FROM media_titles mt
        LEFT JOIN media_title_details d ON d.media_title_id = mt.id
        LEFT JOIN metadataprovider_titles p ON p.id = (SELECT _mpw.id FROM metadataprovider_titles _mpw WHERE _mpw.media_title_id = mt.id AND _mpw.service = :tmdb AND +_mpw.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY _mpw.episodes_fetched_at IS NULL, _mpw.connection_id, _mpw.id LIMIT 1)
        LEFT JOIN metadataprovider_titles v ON v.id = (SELECT _mpw.id FROM metadataprovider_titles _mpw WHERE _mpw.media_title_id = mt.id AND _mpw.service = :tvdb AND +_mpw.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY _mpw.episodes_fetched_at IS NULL, _mpw.connection_id, _mpw.id LIMIT 1)
        LEFT JOIN mediaserver_titles ms ON ms.id = (SELECT x.id FROM mediaserver_titles x WHERE x.media_title_id = mt.id AND x.remote_episode_orders_json IS NOT NULL AND x.matched_another_work = 0 AND +x.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL) ORDER BY x.connection_id, x.id LIMIT 1) AND +ms.connection_id IN (SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL)
        LEFT JOIN (SELECT DISTINCT me.media_title_id FROM mediaserver_entries se INDEXED BY idx_mediaserver_entries_shown_episode CROSS JOIN media_entries me ON me.id = se.media_entry_id JOIN connections c ON c.id = se.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL AND c.episodes_unread_since IS NULL WHERE se.shown_episode IS NOT NULL) wrong ON wrong.media_title_id = mt.id
        LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = mt.id AND c.service = :tmdb
        WHERE mt.kind = :kind
        AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL WHERE mi.media_title_id = mt.id)
        SQL;

    public function targetVersion(): int
    {
        return 282;
    }

    public function describe(): string
    {
        return 'Storing the episode order group of each series';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::episodeOrderGroupStatements() as $sql) {
            /* sql-identifier: episodeOrderGroupStatements() returns only literal DDL */
            if (!$db->exec($sql)) {
                return self::failure('Could not create the episode order groups: ' . $db->lastErrorMsg());
            }
        }
        $fill = $db->prepare(
            "INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
             SELECT mt.id, g.grp, COALESCE(mt.title, ''), 0 FROM media_titles mt
               LEFT JOIN (SELECT id, grp FROM (" . self::GROUPED . ")) g ON g.id = mt.id
              WHERE mt.kind = :kind
             ON CONFLICT(media_title_id) DO UPDATE SET review_group = excluded.review_group, sort_title = excluded.sort_title, owed = 0",
        );
        if ($fill === false) {
            /** @var Result<null> */
            return Result::databaseFailure('Could not prepare the episode order groups: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $fill->bindValue(':tmdb', 'themoviedb', SQLITE3_TEXT);
        $fill->bindValue(':tvdb', 'thetvdb', SQLITE3_TEXT);
        $fill->bindValue(':kind', 'series', SQLITE3_TEXT);
        $filled = $fill->execute();
        $fill->close();
        if ($filled === false) {
            return self::failure('Could not fill the episode order groups: ' . $db->lastErrorMsg());
        }
        if (!$db->exec("INSERT INTO cache_episode_order_group_marks (source, last_id)
                         SELECT 'media_files', COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0)
                         ON CONFLICT(source) DO UPDATE SET last_id = excluded.last_id")) {
            return self::failure('Could not mark the files the episode order groups read: ' . $db->lastErrorMsg());
        }

        /** @var Result<null> */
        return Result::success('Episode order groups stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
