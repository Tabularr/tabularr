<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;

/**
 * v258 to v259: a metadata provider row keeps the small facts TMDB and TheTVDB already answer
 * beside what the merge reads, such as a series' networks and air days, a movie's budget, and an
 * episode's finale and rating, so the media table can show them.
 *
 * The columns arrive empty, and no stored value or fetch time changes. Every fetched title is
 * marked due by `METADATA_PROVIDER_NEW_FACTS_SPREAD_DAYS` from today, so the daily refresh fetches
 * a slice of them each day and fills the columns over that many days rather than in one burst. A
 * title fetched for any other reason before then fills them and loses the mark.
 */
final class V259MetadataProviderFacts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 259;
    }

    public function describe(): string
    {
        return 'Keeping the networks, air days, budgets, finales, and other small facts a metadata provider answers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (CurrentSchema::METADATA_PROVIDER_FACT_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                if (!$ddl->addColumnIfMissing($table, $column, $definition)) {
                    return Result::databaseFailure('Could not add ' . $table . '.' . $column . ': ' . $db->lastErrorMsg())->withCategory($category);
                }
            }
        }
        if ($db->exec(CurrentSchema::METADATA_PROVIDER_REFETCH_DUE_INDEX) === false) {
            return Result::databaseFailure('Could not create the metadata provider refetch index: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $due = substr(DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) + SettingsRegistry::METADATA_PROVIDER_NEW_FACTS_SPREAD_DAYS * 86400), 0, 10);
        $stmt = $db->prepare('UPDATE metadataprovider_titles SET refetch_due_by = :due WHERE fetched_at IS NOT NULL AND refetch_due_by IS NULL');
        if ($stmt === false) {
            return Result::databaseFailure('Failed preparing the metadata provider refetch mark: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $stmt->bindValue(':due', $due, SQLITE3_TEXT);
        if ($stmt->execute() === false) {
            return Result::databaseFailure('Failed marking the fetched metadata provider titles due: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Metadata provider fact columns ensured and fetched titles marked due by ' . $due . '.', LogLevel::Debug)->withCategory($category);
    }
}
