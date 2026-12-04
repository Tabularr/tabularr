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
 * v207 to v208: the merge picks a summary, a tagline, an original title, the countries, and a
 * collection for a title, and a summary for a season and an episode.
 *
 * Every column arrives empty, and the sources' rows hold the values already. The step owes a
 * merge of the library, which the next scan repays with no request to any source. It deletes
 * nothing.
 */
final class V208MergedTexts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 208;
    }

    public function describe(): string
    {
        return 'Storing the summary, tagline, original title, countries, and collection the merge picks';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::MERGED_TEXT_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }
        $owed = $db->exec(
            "INSERT INTO metadata_merge_debts (job_id, recorded_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM media_titles)
             ON CONFLICT (job_id) DO NOTHING",
        );
        if ($owed === false) {
            return Result::databaseFailure('Could not owe the merge of the new values: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Merged texts added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
