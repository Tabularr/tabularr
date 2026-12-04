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
 * v212 to v213: creates `media_title_metadata_choices`, what a person chose for one title's metadata,
 * and the columns that show it on each title.
 *
 * The table arrives empty. The step owes a merge of the library, which the next scan repays with no
 * request to any source, so each title says which source goes first for it.
 */
final class V213TitleMetadataChoices implements MigrationStep
{
    public function targetVersion(): int
    {
        return 213;
    }

    public function describe(): string
    {
        return 'Holding the metadata choices a person makes for one title';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::titleMetadataChoicesDdl())) {
            return Result::databaseFailure('Could not create media_title_metadata_choices: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        foreach (CurrentSchema::MERGED_CHOICE_COLUMNS as $column => $definition) {
            $ddl->addColumnIfMissing('media_title_details', $column, $definition);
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

        return Result::success('Metadata choice table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
