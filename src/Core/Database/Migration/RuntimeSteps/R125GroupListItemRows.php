<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.job_data_group_items` and moves the lists a run kept for its Undo into it, one
 * row for each item, because an append to a list kept inside the group's JSON rewrote the whole
 * list, which made a run that moves many files slower with every file it moved.
 *
 * Only the `rename-moves` group holds such lists, and each of its keys whose value is an array is
 * one list. Its items keep their order, and the lists keep the order they had in the group, so
 * Undo Rename reads them as before. The group keeps its other values and its `created_at`, which
 * the lists' readers take as the time the run began them. An item already moved is not moved
 * again, so a step that stopped partway is finished by the next start, and a runtime database
 * without `job_data_groups` has no list to move.
 */
final class R125GroupListItemRows implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 125;
    }

    public function describe(): string
    {
        return 'Keeping each move a run writes down, so that its renames can be undone, as a row of its own';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::groupListItemStatements() as $sql) {
            /* sql-identifier: groupListItemStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.job_data_group_items: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        if (!$ddl->columnExists($main, 'job_data_groups', 'data_json')) {
            return Result::success('runtime.job_data_group_items is ready, and no group held a list to move.', LogLevel::Debug)->withCategory($category);
        }

        $moved = $main->exec(
            "INSERT OR IGNORE INTO \"runtime\".\"job_data_group_items\" (job_id, group_key, list_key, position, item_json)
             SELECT g.job_id, g.group_key, l.key, CAST(e.key AS INTEGER),
                    CASE WHEN e.type IN ('object', 'array') THEN e.value ELSE json_quote(e.value) END
               FROM \"runtime\".\"job_data_groups\" g, json_each(g.data_json) l, json_each(l.value) e
              WHERE g.group_key = 'rename-moves' AND json_valid(g.data_json) AND json_type(g.data_json) = 'object'
                AND l.type = 'array'
              ORDER BY g.job_id, l.id, CAST(e.key AS INTEGER)",
        );
        if (!$moved) {
            return Result::databaseFailure('Could not move the lists of moved files into runtime.job_data_group_items: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $moves = $main->changes();

        $stripped = $main->exec(
            "UPDATE \"runtime\".\"job_data_groups\"
                SET data_json = (
                    SELECT json_group_object(l.key, CASE
                        WHEN l.type = 'object' THEN json(l.value)
                        WHEN l.type = 'true' THEN json('true')
                        WHEN l.type = 'false' THEN json('false')
                        WHEN l.type = 'null' THEN json('null')
                        ELSE l.value END)
                      FROM json_each(job_data_groups.data_json) l
                     WHERE l.type <> 'array')
              WHERE group_key = 'rename-moves' AND json_valid(data_json) AND json_type(data_json) = 'object'
                AND EXISTS (SELECT 1 FROM json_each(job_data_groups.data_json) l WHERE l.type = 'array')",
        );
        if (!$stripped) {
            return Result::databaseFailure('Could not take the moved lists of moved files out of runtime.job_data_groups: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.job_data_group_items holds ' . $moves . ' moved list items.', LogLevel::Debug)->withCategory($category);
    }
}
