<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v303 to v304: Fewest Characters Kept in the Title of Shorten Long Paths for Windows is 12 by
 * default, where it was 20, because an episode's or a movie's title of 12 characters still says
 * which it is, and 20 failed more than twice as many files of a large library.
 *
 * A preset, a schedule, and a run still waiting in the queue that hold the old default of 20 take
 * 12, and so does the preset a waiting run kept, because the panel stores every value it shows,
 * so a stored 20 is the default a person left as it was. A trigger runs its presets, so it follows
 * them. Any other number is one a person chose and stays. A run that started or finished keeps
 * the 20 it ran with, so its Run Info still says what it used.
 *
 * Fewest Characters Kept in the Show's Title and Fewest Characters Kept in the Folder's Title
 * stay 20, because a show's title or a title folder cut to 12 characters is too short, so the
 * step leaves them alone.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds no 20 left
 * and changes nothing.
 */
final class V304ShortenTitleFloor implements MigrationStep
{
    /** The task's key. */
    public const string TASK_KEY = '180674e4';

    /** The option whose default moved. */
    public const string OPTION = 'fewest_title_characters';

    /** The default before this version. */
    public const int OLD_DEFAULT = 20;

    /** The default from this version. */
    public const int NEW_DEFAULT = 12;

    /**
     * Each table that stores the task's options in `options_json`, with the rows of it that a
     * later run reads: every preset and schedule, and a run, or the preset it kept, only while
     * the run waits in the queue.
     */
    private const array OPTION_TABLES = [
        'task_presets'         => '1',
        'schedules'            => '1',
        'jobs'                 => "status = 'queued'",
        'job_preset_snapshots' => "job_id IN (SELECT id FROM jobs WHERE status = 'queued')",
    ];

    public function targetVersion(): int
    {
        return 304;
    }

    public function describe(): string
    {
        return 'Giving a saved run of Shorten Long Paths for Windows the new fewest characters of a title';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        foreach (self::OPTION_TABLES as $table => $waiting) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key') || (str_contains($waiting, 'status') && !$ddl->columnExists('jobs', 'status'))) {
                continue;
            }
            /* sql-identifier: $table and $waiting come from OPTION_TABLES */
            $done = $this->rewrite($runner, "SELECT rowid AS row_id, options_json AS stored FROM {$table} WHERE task_key = :key AND options_json LIKE :option AND {$waiting}", "UPDATE {$table} SET options_json = :stored WHERE rowid = :id");
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('A saved run of Shorten Long Paths for Windows that held the old default keeps 12 characters of a title.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * A run's options of the task with the old default of the title's floor replaced by the new
     * one, and any other value as it was. The value counts as the old default whether it is
     * stored as a number or as text.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        if ($taskKey !== self::TASK_KEY || !array_key_exists(self::OPTION, $options)) {
            return $options;
        }
        $value = $options[self::OPTION];
        if ($value === self::OLD_DEFAULT || $value === (string) self::OLD_DEFAULT) {
            $options[self::OPTION] = self::NEW_DEFAULT;
        }

        return $options;
    }

    /** @return Result<null> */
    private function rewrite(SqliteStatementRunner $runner, string $select, string $update): Result
    {
        $category = LogCategory::forClass(self::class);
        $rows = $runner->fetchAll($select, [
            ':key'    => [self::TASK_KEY, SQLITE3_TEXT],
            ':option' => ['%"' . self::OPTION . '"%', SQLITE3_TEXT],
        ], 'Read the stored options of the task', $category);
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['stored'] ?? null);
            $decoded = Json::decodeStored($stored, $error);
            if ($error !== null || !is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                continue;
            }
            $next = self::options(self::TASK_KEY, $decoded);
            // A row the step leaves as it was keeps its own bytes, as a person may have written them by hand.
            $encoded = $next === $decoded ? null : Json::encodeStored($next);
            if ($encoded === null || $encoded === $stored) {
                continue;
            }
            $saved = $runner->execute($update, [':stored' => [$encoded, SQLITE3_TEXT], ':id' => [RowCast::int($row['row_id'] ?? null), SQLITE3_INTEGER]], 'Store the options with the new default', $category);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return Result::success('Rewrote the stored options.', LogLevel::Debug)->withCategory($category);
    }
}
