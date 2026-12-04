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
 * v220 to v221: adds each series' next episode and how its number stands in the metadata
 * provider's order, and whether a person hid its warning.
 *
 * Every column arrives empty. The step owes a merge of the library where a provider holds
 * episodes, which the next scan repays with no request to any source.
 */
final class V221NextEpisode implements MigrationStep
{
    public function targetVersion(): int
    {
        return 221;
    }

    public function describe(): string
    {
        return 'Holding each series\' next episode and how its number stands in the episode order';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::NEXT_EPISODE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        foreach ([
            CurrentSchema::NEXT_EPISODE_INDEX,
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM metadataprovider_titles WHERE episodes_fetched_at IS NOT NULL)
             ON CONFLICT (job_id) DO NOTHING",
        ] as $sql) {
            /* sql-identifier: literal SQL of this class and CurrentSchema's own constant */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the next episodes: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Next episodes added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
