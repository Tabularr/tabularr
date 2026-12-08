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
 * v309 to v310: the groups of Metadata Matches' Episode Matching area are worked out over the
 * orders of TMDB and TVDB alike and over what every media server shows, so every stored group is
 * marked as owed a new grouping, which the background runner stores in batches. See
 * `EpisodeOrderGrouping`.
 *
 * The rules read two columns no trigger watched, `metadataprovider_titles.episode_order_source`
 * and `mediaserver_entries.shown_episode_hidden_at`, so the step drops each trigger
 * {@see CurrentSchema::episodeOrderGroupStatements()} names and creates it again as those
 * statements build it, because a trigger that exists
 * is never replaced by its `CREATE TRIGGER IF NOT EXISTS`. It then marks every series as owed and
 * adds a row for a series that has none.
 *
 * The next episode of a series is judged in the order Tabularr numbers the series by, TMDB's or
 * TheTVDB's, which `MetadataProviderNumberingRow` names, so the step also owes a merge, in
 * `media_title_owed_merges`, to each series with a stored next episode, and that merge works out
 * `next_episode_fit`, `next_episode_place`, and `next_episode_order` again from the rows the
 * providers already wrote, with no request to any of them. The debt is one of values gained, so a
 * plain merge settles it. One transaction covers the step, so a failure changes nothing, and a
 * second run does the same again.
 */
final class V310EpisodeOrderGroupRules implements MigrationStep
{
    public function targetVersion(): int
    {
        return 310;
    }

    public function describe(): string
    {
        return 'Grouping every series again by the episode orders of every provider and what every media server shows';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $failed = self::regroup($db);
        if ($failed !== null) {
            $db->exec('ROLLBACK');

            return self::failure($failed);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit the new episode order groups: ' . $message);
        }

        /** @var Result<null> */
        return Result::success('Every series is owed a new episode order group.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Creates the triggers again and marks every series, or says what failed. */
    private static function regroup(SqliteConnection $db): ?string
    {
        foreach (CurrentSchema::episodeOrderGroupStatements() as $sql) {
            if (preg_match('/^CREATE TRIGGER IF NOT EXISTS (cache_episode_order_groups_\w+)/', $sql, $named) !== 1) {
                continue;
            }
            /* sql-identifier: the name is a word of the literal DDL episodeOrderGroupStatements() returns */
            if (!$db->exec('DROP TRIGGER IF EXISTS ' . $named[1])) {
                return 'Could not drop the trigger ' . $named[1] . ': ' . $db->lastErrorMsg();
            }
        }
        foreach (CurrentSchema::episodeOrderGroupStatements() as $sql) {
            /* sql-identifier: episodeOrderGroupStatements() returns only literal DDL */
            if (!$db->exec($sql)) {
                return 'Could not create the episode order groups: ' . $db->lastErrorMsg();
            }
        }
        if (!$db->exec("INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
                         SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE kind = 'series'
                         ON CONFLICT(media_title_id) DO UPDATE SET owed = 1")) {
            return 'Could not mark every series as owed a new episode order group: ' . $db->lastErrorMsg();
        }
        if (!$db->exec("INSERT INTO media_title_owed_merges (media_title_id, owed_at, generation, data_went)
                         SELECT d.media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0
                           FROM media_title_details d JOIN media_titles mt ON mt.id = d.media_title_id AND mt.kind = 'series'
                          WHERE d.next_episode_number IS NOT NULL
                         ON CONFLICT(media_title_id) DO UPDATE SET owed_at = excluded.owed_at, generation = generation + 1")) {
            return 'Could not owe a merge to the series with a next episode: ' . $db->lastErrorMsg();
        }

        return null;
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
