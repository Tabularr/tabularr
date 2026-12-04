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
 * v175 to v176: the metadata provider season and episode tables, the episode order columns,
 * Plex's own episode order on `mediaserver_titles`, and `owed_title_merges`.
 *
 * `metadataprovider_title_choices` is rebuilt so its match half may be NULL, because a person
 * may choose an episode order without confirming a match. Every row it held is a confirmed
 * match and is copied as it was.
 */
final class V176MetadataProviderEpisodes implements MigrationStep
{
    /** @var array<string, string> */
    private const array TITLE_COLUMNS = [
        'episode_order'           => 'TEXT',
        'episode_order_name'      => 'TEXT',
        'episode_order_request'   => 'TEXT',
        'episode_order_source'    => 'TEXT',
        'episode_order_fell_back' => 'INTEGER NOT NULL DEFAULT 0 CHECK (episode_order_fell_back IN (0, 1))',
        'episode_orders_json'     => 'TEXT',
        'episodes_fetched_at'     => 'TEXT',
        'episodes_failure'        => 'TEXT',
    ];

    public function targetVersion(): int
    {
        return 176;
    }

    public function describe(): string
    {
        return 'Storing the seasons and episodes a metadata provider answers, in the chosen episode order';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::tables() as $sql) {
            /* sql-identifier: tables() returns only literal DDL */
            if (!$db->exec($sql)) {
                return self::failure('Could not create the metadata provider episode tables: ' . $db->lastErrorMsg());
            }
        }
        foreach (self::TITLE_COLUMNS as $column => $definition) {
            $ddl->addColumnIfMissing('metadataprovider_titles', $column, $definition);
        }
        $ddl->addColumnIfMissing('mediaserver_titles', 'episode_order', 'TEXT');

        if ($ddl->columnExists('metadataprovider_title_choices', 'episode_order')) {
            return Result::success('Metadata provider episode tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $rebuilt = $db->exec('ALTER TABLE metadataprovider_title_choices RENAME TO metadataprovider_title_choices_v174')
            && $db->exec(CurrentSchema::METADATA_PROVIDER_TITLE_CHOICES_DDL)
            && $db->exec('/* plan-audit-allow */ INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at)
                SELECT media_title_id, service, provider_id, confirmed_at FROM metadataprovider_title_choices_v174')
            && $db->exec('DROP TABLE metadataprovider_title_choices_v174');
        if (!$rebuilt) {
            return self::failure('Could not rebuild metadataprovider_title_choices: ' . $db->lastErrorMsg());
        }

        return Result::success('Metadata provider episode tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tables as this step made them, with `owed_title_merges` under the name it had then.
     *
     * @return list<string>
     */
    private static function tables(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS metadataprovider_volumes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                service TEXT NOT NULL,
                season_number INTEGER NOT NULL,
                name TEXT,
                air_date TEXT,
                episode_count INTEGER,
                fetched_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (media_title_id, connection_id, season_number),
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY (connection_id) REFERENCES connections(id)
            )',
            CurrentSchema::metadataProviderEntriesDdl('metadataprovider_entries'),
            'CREATE TABLE IF NOT EXISTS owed_title_merges (
                media_title_id INTEGER PRIMARY KEY,
                owed_at TEXT NOT NULL,
                generation INTEGER NOT NULL DEFAULT 1,
                data_went INTEGER NOT NULL DEFAULT 1,
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_metadataprovider_volumes_fetched ON metadataprovider_volumes(fetched_at)',
            ...CurrentSchema::METADATA_PROVIDER_ENTRIES_INDEXES,
            CurrentSchema::METADATA_PROVIDER_ENTRIES_PROVIDER_ID_INDEX,
            CurrentSchema::METADATA_PROVIDER_ENTRY_MATCHES_DDL,
            CurrentSchema::episodeOrdersDdl(),
            CurrentSchema::METADATA_PROVIDER_EPISODE_ORDERS_INDEX,
            CurrentSchema::MEDIA_SERVER_ORDER_CHANGES_DDL,
            CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_DDL,
            CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_SHOW_INDEX,
            CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_JOB_INDEX,
        ];
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
