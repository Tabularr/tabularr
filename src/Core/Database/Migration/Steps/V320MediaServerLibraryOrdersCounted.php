<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v319 to v320: a change to the episode order a media server library shows its series in moves the
 * change count of `mediaserver_libraries`, so the halves of Media Server: No Match, which read that
 * order for a Plex show set to none of its own, are stored once for every process and kept until a
 * table they read changes, see {@see \App\Web\Repositories\EpisodeOrderReviewRepository::serverGroups()}.
 *
 * It replaces the table's update trigger, and it names the counted columns in the table's row of
 * `app_table_changes` and moves its count once, so no worker keeps a value it read under the old
 * columns. It changes no other data. One transaction covers it, so a failure changes nothing, and a
 * second run changes nothing either.
 */
final class V320MediaServerLibraryOrdersCounted implements MigrationStep
{
    /**
     * The table this step counts anew, copied from {@see TableChangeCounts} when the step shipped,
     * so a later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool, changed: bool}>
     */
    private const array TABLES = [
        'mediaserver_libraries' => ['columns' => ['connection_id', 'service', 'remote_library_id', 'uuid', 'title', 'library_type', 'created_at', 'reads_nfo', 'episode_order'], 'inserts' => true, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 320;
    }

    public function describe(): string
    {
        return 'Counting a change to the episode order of a media server library';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $counted = $db->prepare('UPDATE app_table_changes SET columns = :columns, changes = changes + 1 WHERE name = :name AND columns IS NOT :columns');
        if ($counted === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not prepare the counted columns: ' . $error)->withCategory($category);
        }
        foreach (self::TABLES as $table => $watch) {
            /* sql-identifier: a table name from this step's own list */
            if ($db->exec('DROP TRIGGER IF EXISTS app_table_changes_' . $table . '_updated') === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not drop the update trigger of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->bindValue(':columns', implode(',', $watch['columns']), SQLITE3_TEXT);
            $counted->bindValue(':name', $table, SQLITE3_TEXT);
            if ($counted->execute() === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not name the counted columns of ' . $table . ': ' . $error)->withCategory($category);
            }
            $counted->reset();
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not create the table change counts: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Changes to the episode order of a media server library counted.', LogLevel::Debug)->withCategory($category);
    }
}
