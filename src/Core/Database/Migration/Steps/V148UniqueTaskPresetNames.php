<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/** Renames duplicate preset names before enforcing uniqueness across tasks. */
final class V148UniqueTaskPresetNames implements MigrationStep
{
    public function targetVersion(): int
    {
        return 148;
    }

    public function describe(): string
    {
        return 'Making task preset names unique ignoring case';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the preset name migration: ' . $db->lastErrorMsg());
        }
        $handler = new ResultHandler($logger);
        $renamed = $this->renameDuplicates(new SqliteStatementRunner($db, $logger), $handler)
            ->log($handler, __METHOD__);
        $error = $renamed->isFailure() ? $renamed->getMessage() : null;
        if ($error === null && !$db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_name ON task_presets(preset_name COLLATE NOCASE)')) {
            $error = $db->lastErrorMsg();
        }
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not make preset names unique: ' . $error);
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the preset name migration: ' . $error);
        }
        return Result::success('Task preset names are unique.');
    }

    /**
     * Renames later ids while reserving every existing name before choosing a suffix.
     * @return Result<null>
     */
    private function renameDuplicates(SqliteStatementRunner $runner, ResultHandler $handler): Result
    {
        $rows = $runner->fetchAll('SELECT id, preset_name FROM task_presets
            WHERE id NOT IN (SELECT MIN(id) FROM task_presets GROUP BY preset_name COLLATE NOCASE)
            ORDER BY id', [], __METHOD__)->log($handler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id']);
            $name = RowCast::string($row['preset_name']);
            $suffix = 2;
            do {
                $candidate = $name . ' (' . $suffix++ . ')';
                $taken = $runner->exists(
                    'SELECT 1 FROM task_presets WHERE preset_name = :name COLLATE NOCASE',
                    [':name' => [$candidate, SQLITE3_TEXT]],
                    __METHOD__,
                )->log($handler, __METHOD__);
                if ($taken->isFailure()) {
                    return $taken;
                }
            } while ($taken->getValue());
            $written = $runner->execute(
                'UPDATE task_presets SET preset_name = :name WHERE id = :id',
                [':name' => [$candidate, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                __METHOD__,
            )->log($handler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
        }
        return Result::success();
    }
}
