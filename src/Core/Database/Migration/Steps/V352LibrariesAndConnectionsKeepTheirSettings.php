<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v351 to v352: the `libraries`, `library_paths`, and `connections` tables keep every setting of a
 * library, a library path, and a connection, because the database is now their one store and
 * config.json keeps only the machine's wiring.
 *
 * Each table gets `settings_json`, which holds the settings its columns do not, as config.json
 * spelled them, and `position`, the order in which a person listed them. The rows start with no
 * settings and in the order of their ids. The start that follows this step imports config.json's
 * libraries and connections a last time, which fills both, see
 * {@see \App\Library\Services\LibrariesAndConnectionsStart}.
 *
 * It also deletes the app settings in which the sync of config.json into the tables kept its state,
 * because nothing reads them once the database is the one store.
 */
final class V352LibrariesAndConnectionsKeepTheirSettings implements MigrationStep
{
    public const array TABLES = ['libraries', 'library_paths', 'connections'];

    /**
     * The app settings of the retired sync of config.json into the tables, and the markers of the
     * three retired migrations of config.json's connections and restore monitoring.
     */
    public const array RETIRED_SETTINGS = [
        'connections.migration.media_manager_scan_requests_v1',
        'connections.migration.scan_requests_v1',
        'config_sync.blocked_affected',
        'config_sync.blocked_live_total',
        'config_sync.blocked_at',
        'config_sync.claimed_until',
        'config_sync.config_json_hash',
        'config_sync.config_json_mtime',
        'config_sync.failed_hold',
        'config_sync.last_sync_direction',
        'config_sync.last_synced_at',
        'config_sync.schema_version',
        'ui.migration.retire_monitor_on_restore_v1',
    ];

    public function targetVersion(): int
    {
        return 352;
    }

    public function describe(): string
    {
        return 'Making room for every setting of the libraries and the connections';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $table) {
            $ddl->addColumnIfMissing($table, 'settings_json', "TEXT NOT NULL DEFAULT '{}'");
            $ddl->addColumnIfMissing($table, 'position', 'INTEGER NOT NULL DEFAULT 0');
            /* sql-identifier: the table is one of the literal TABLES */
            if (!$db->exec('UPDATE ' . $table . ' SET position = id WHERE position = 0')) {
                return Result::databaseFailure(sprintf('Could not set the order of the rows of %s: %s', $table, $db->lastErrorMsg()))
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        /* sql-identifier: the keys are the literal RETIRED_SETTINGS */
        if (!$db->exec("DELETE FROM app_settings WHERE setting_key IN ('" . implode("', '", self::RETIRED_SETTINGS) . "')")) {
            return Result::databaseFailure('Could not delete the settings of the retired config.json sync: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The libraries, their paths, and the connections have room for every setting.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
