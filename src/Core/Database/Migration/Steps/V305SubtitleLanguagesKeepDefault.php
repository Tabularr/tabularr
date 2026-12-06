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
 * v304 to v305: Subtitle Languages to Keep of Remove Subtitles in Other Languages is `en` and
 * `mul` by default, where it was `en`, `und`, and `mul`, because Remove Undetermined Subtitles
 * decides a track tagged `und` before the list is read, so `und` in the list changed nothing and
 * only made a person wonder what it did.
 *
 * A preset, a schedule, and a run still waiting in the queue that hold the old default take the
 * new one, and so does the preset a waiting run kept, because the panel stores every value it
 * shows, so a stored list of exactly those three languages, in any order, is the default a person
 * left as it was. Any other list is one a person chose and stays, `und` included. A run that
 * started or finished keeps the list it ran with, so its Run Info still says what it used.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds no old
 * default left and changes nothing.
 */
final class V305SubtitleLanguagesKeepDefault implements MigrationStep
{
    /** The task's key. */
    public const string TASK_KEY = '5cf91dee';

    /** The option whose default moved. */
    public const string OPTION = 'languages_to_keep';

    /** @var list<string> The default before this version. */
    public const array OLD_DEFAULT = ['en', 'und', 'mul'];

    /** @var list<string> The default from this version. */
    public const array NEW_DEFAULT = ['en', 'mul'];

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
        return 305;
    }

    public function describe(): string
    {
        return 'Taking und out of a saved run of Remove Subtitles in Other Languages that held the old default';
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

        return Result::success('A saved run of Remove Subtitles in Other Languages that held the old default keeps English and Multiple languages.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * A run's options of the task with the old default list replaced by the new one, and any other
     * list as it was. The list counts as the old default whatever the order and the capitals of its
     * three languages.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        if ($taskKey !== self::TASK_KEY || !is_array($options[self::OPTION] ?? null)) {
            return $options;
        }
        $held = [];
        foreach ($options[self::OPTION] as $language) {
            if (!is_string($language)) {
                return $options;
            }
            $held[] = strtolower(trim($language));
        }
        $old = self::OLD_DEFAULT;
        sort($held);
        sort($old);
        if ($held === $old) {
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
