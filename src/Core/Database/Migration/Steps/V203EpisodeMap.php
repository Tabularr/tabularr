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
 * v202 to v203: the episode map, which says which of a metadata provider's episodes each media
 * entry is.
 *
 * The map arrives empty. The step owes a merge of the library where a provider holds episodes,
 * which the next scan repays, and the merge builds the map. Until then the provider's season and
 * episode columns read nothing, and every stored name, date, and duration stays. It deletes
 * nothing.
 */
final class V203EpisodeMap implements MigrationStep
{
    /**
     * The columns this step adds, copied from {@see CurrentSchema::METADATA_PROVIDER_EPISODE_MAP_COLUMNS}
     * when the step shipped, so the provider row's columns that V372EpisodeMapTitles later moved to a
     * table of their own are still added here, where the steps after this one read them.
     *
     * @var array<string, array<string, string>>
     */
    private const array COLUMNS = [
        'metadataprovider_titles' => [
            'episodes_at_number'     => 'INTEGER',
            'episodes_at_another'    => 'INTEGER',
            'episodes_without_match' => 'INTEGER',
            'episode_map_key'        => 'TEXT',
        ],
        'metadataprovider_volumes' => [
            'joined' => 'INTEGER NOT NULL DEFAULT 0 CHECK (joined IN (0, 1))',
        ],
    ];

    public function targetVersion(): int
    {
        return 203;
    }

    public function describe(): string
    {
        return 'Adding the episode map, which joins each file to a metadata provider\'s episode';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        foreach ([
            CurrentSchema::METADATA_PROVIDER_ENTRY_MATCHES_DDL,
            CurrentSchema::METADATA_PROVIDER_ENTRIES_PROVIDER_ID_INDEX,
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM metadataprovider_titles WHERE episodes_fetched_at IS NOT NULL)
             ON CONFLICT (job_id) DO NOTHING",
        ] as $sql) {
            /* sql-identifier: literal SQL of this class and CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the episode map: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Episode map added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
