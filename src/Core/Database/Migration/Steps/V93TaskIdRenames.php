<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v92 to v93: eight task ids take the name of their class, and none names a product.
 *
 * Every table that stores a task id is rewritten in one transaction, as V82 did for
 * `clean-subtitles`, so history, processed-file markers, staged outputs, presets and
 * schedules stay attached to the task. A webhook or script outside the app that names an
 * old id stops matching, and its owner edits it. `runtime.db` holds run history and keeps
 * the old ids, as V85 decided. A task's log file takes the new name, and the old file ages
 * out through `LogFilePruner`.
 *
 * A default preset keeps the name and description the app generated for it, so the one
 * whose task label changed is renamed when it still holds the generated text, as V87 did.
 * See docs/DATABASE.md "Schema and migrations", session 3A.
 */
final class V93TaskIdRenames implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** @var array<string, string> old id to new id */
    public const array TASK_IDS = [
        'subfixer'                   => 'fix-subtitles',
        'remove-non-english-subs'    => 'remove-non-english-subtitles',
        'fix-framecount'             => 'fix-frame-count',
        'fix-isstreamable'           => 'fix-is-streamable',
        'fix-streamsize'             => 'fix-stream-size',
        'rename-arr-media-files'     => 'rename-media-manager-files',
        'update-arr-file-languages'  => 'update-media-manager-file-languages',
        'find-sonarr-orphaned-files' => 'find-untracked-episode-files',
    ];

    /**
     * The tables that store a task id. A processed-file marker is keyed by its task id, so
     * a marker already stored under the new id is replaced by the old id's.
     *
     * @var array<string, bool> table to whether the update replaces a colliding row
     */
    private const array TABLES = [
        'jobs'                 => false,
        'job_preset_snapshots' => false,
        'task_presets'         => false,
        'media_file_events'    => false,
        'task_file_processed'  => true,
        'schedules'            => false,
        'staged_outputs'       => false,
    ];

    /**
     * Per new task id, the default preset name and description the app generated, and
     * today's.
     *
     * @var array<string, array{name: array{0: string, 1: string}, description: array{0: string, 1: string}}>
     */
    public const array GENERATED_PRESETS = [
        'find-untracked-episode-files' => [
            'name'        => ['Default - Find Sonarr Orphaned Files', 'Default - Find Untracked Episode Files'],
            'description' => ['Find media files that are no longer tracked by Sonarr.', 'Find episode files that Sonarr does not track.'],
        ],
    ];

    public function targetVersion(): int
    {
        return 93;
    }

    public function describe(): string
    {
        return 'Renaming eight task IDs to match their classes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rewritten = $this->rewriteAll($db, $ddl);
        if ($rewritten->isFailure()) {
            $db->exec('ROLLBACK');
            return $rewritten;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Task IDs renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function rewriteAll(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        foreach (self::TABLES as $table => $replace) {
            $renamed = $this->renameTaskIds($db, $ddl, $table, $replace);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }

        return $this->renamePresets($db, $ddl);
    }

    /** @return Result<null> */
    private function renameTaskIds(SqliteConnection $db, SchemaDdlOperations $ddl, string $table, bool $replace): Result
    {
        if (!$ddl->columnExists($table, 'task_id')) {
            return Result::success($table . '.task_id absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statement = $db->prepare(
            'UPDATE' . ($replace ? ' OR REPLACE ' : ' ') . SqlIdentifier::quote($table)
            . ' SET task_id = :new WHERE task_id = :old',
        );
        if ($statement === false) {
            return Result::databaseFailure(
                'Could not prepare the task ID rename for ' . $table . ': ' . $db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach (self::TASK_IDS as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $statement->close();
                return Result::databaseFailure(
                    'Could not rename the task ID ' . $old . ' in ' . $table . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success($table . ' task IDs renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function renamePresets(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('task_presets', 'preset_name') || !$ddl->columnExists('task_presets', 'description')) {
            return Result::success('task_presets absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach (['preset_name' => 'name', 'description' => 'description'] as $column => $field) {
            $statement = $db->prepare(
                'UPDATE task_presets SET ' . $column . ' = :new WHERE task_id = :task_id AND ' . $column . ' = :old',
            );
            if ($statement === false) {
                return Result::databaseFailure(
                    'Could not prepare the rename for task_presets.' . $column . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }

            foreach (self::GENERATED_PRESETS as $taskId => $texts) {
                $statement->reset();
                $statement->bindValue(':task_id', $taskId, SQLITE3_TEXT);
                $statement->bindValue(':old', $texts[$field][0], SQLITE3_TEXT);
                $statement->bindValue(':new', $texts[$field][1], SQLITE3_TEXT);
                if ($statement->execute() === false) {
                    $statement->close();
                    return Result::databaseFailure(
                        'Could not rename the ' . $taskId . ' preset ' . $field . ': ' . $db->lastErrorMsg(),
                    )->withCategory(LogCategory::forClass(self::CATEGORY));
                }
            }
            $statement->close();
        }

        return Result::success('task_presets renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
