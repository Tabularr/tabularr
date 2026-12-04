<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v201 to v202: a media server's episode keeps the ids the server sends, a show keeps the order
 * its server names, and a metadata provider may list several episodes at one number.
 *
 * The media server columns arrive empty, and the next sync of each server fills them. A Jellyfin
 * or Emby library of series loses its incremental baseline, so that read is a full one.
 * `metadataprovider_entries` is rebuilt, because its unique key gains `position`, and keeps every
 * row at position 1. A title whose stored TMDB episodes are a group's loses the request they were
 * fetched under, so the next provider pass that reaches it numbers them again.
 */
final class V202MediaServerEpisodeIds implements MigrationStep, LeavesRefreshOwed
{
    private const string COPIED_COLUMNS = 'id, media_title_id, connection_id, service, season_number, episode_number, absolute_number, '
        . 'provider_id, name, air_date, duration, still_path, fetched_at, created_at, updated_at';

    public function targetVersion(): int
    {
        return 202;
    }

    public function describe(): string
    {
        return 'Storing the episode IDs and the episode order each media server sends';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'media_server_episode_ids',
                preset    : 'scan-and-update',
                mediaKinds: [MediaKind::Series],
                title     : 'Media server episode IDs',
                benefit   : 'Says which TMDB, TVDB, and IMDb episode Plex, Jellyfin, and Emby show for each file.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::MEDIA_SERVER_EPISODE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
                if (!$ddl->columnExists($table, $column)) {
                    return self::failure(sprintf('Could not add %s.%s: %s', $table, $column, $db->lastErrorMsg()));
                }
            }
        }
        if ($ddl->columnExists('mediaserver_libraries', 'remote_saved_watermark') && $db->exec(
            "UPDATE mediaserver_libraries SET remote_saved_watermark = NULL, walked_entry_total = NULL
              WHERE service IN ('jellyfin', 'emby') AND COALESCE(library_type, '') NOT IN ('movies', 'music')
                AND remote_saved_watermark IS NOT NULL",
        ) === false) {
            return self::failure('Could not clear the incremental baselines: ' . $db->lastErrorMsg());
        }
        if ($ddl->columnExists('metadataprovider_entries', 'position')) {
            return Result::success('Media server episode IDs ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $rebuilt = $this->rebuild($db);
        if ($rebuilt->isFailure()) {
            $db->exec('ROLLBACK');

            return $rebuilt;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('Media server episode IDs ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Copies every provider episode into the new shape with its planner statistics, which the
     * dropped table loses. The unique key's statistics gain one value for `position`, which is 1,
     * because the key was unique without it.
     *
     * @return Result<null>
     */
    private function rebuild(SqliteConnection $db): Result
    {
        $before = $db->querySingle('SELECT COUNT(*) FROM metadataprovider_entries');
        $sequence = $db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'metadataprovider_entries'");
        $analyzed = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_stat1'") === 1;

        $statements = [
            ...($analyzed ? [
                'DROP TABLE IF EXISTS temp.v202_statistics',
                "CREATE TEMP TABLE v202_statistics AS SELECT tbl, idx,
                    CASE WHEN idx LIKE 'sqlite_autoindex%' THEN stat || ' 1' ELSE stat END AS stat
                   FROM sqlite_stat1 WHERE tbl = 'metadataprovider_entries'",
            ] : []),
            'DROP TABLE IF EXISTS metadataprovider_entries_v202',
            CurrentSchema::metadataProviderEntriesDdl('metadataprovider_entries_v202'),
            '/* plan-audit-allow */ INSERT INTO metadataprovider_entries_v202 (' . self::COPIED_COLUMNS . ') SELECT ' . self::COPIED_COLUMNS . ' FROM metadataprovider_entries',
            'DROP TABLE metadataprovider_entries',
            'ALTER TABLE metadataprovider_entries_v202 RENAME TO metadataprovider_entries',
            ...CurrentSchema::METADATA_PROVIDER_ENTRIES_INDEXES,
            ...($analyzed ? [
                'INSERT INTO sqlite_stat1 (tbl, idx, stat) SELECT tbl, idx, stat FROM temp.v202_statistics',
                'DROP TABLE temp.v202_statistics',
            ] : []),
            "UPDATE metadataprovider_titles SET episode_order_request = NULL
              WHERE service = 'themoviedb' AND episodes_fetched_at IS NOT NULL
                AND (episode_order IN ('dvd', 'alternate') OR episode_order_request LIKE 'id:%')",
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: literal DDL from this class and CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return self::failure('Could not rebuild metadataprovider_entries: ' . $db->lastErrorMsg());
            }
        }
        if (is_int($sequence)) {
            $kept = $db->exec(
                "INSERT INTO sqlite_sequence (name, seq) SELECT 'metadataprovider_entries', 0
                  WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'metadataprovider_entries')",
            ) && $db->exec('UPDATE sqlite_sequence SET seq = MAX(seq, ' . $sequence . ") WHERE name = 'metadataprovider_entries'");
            if (!$kept) {
                return self::failure('Could not keep the metadataprovider_entries sequence: ' . $db->lastErrorMsg());
            }
        }
        $after = $db->querySingle('SELECT COUNT(*) FROM metadataprovider_entries');
        if (!is_int($before) || $after !== $before) {
            return self::failure('The metadataprovider_entries rebuild did not keep every row.');
        }

        return Result::success('metadataprovider_entries rebuilt.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
