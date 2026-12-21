<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v156 to v157: `task_presets.uid` holds each preset's portable id, unique where set, and
 * every existing row gets one. A settings bundle matches presets on it. The column has no
 * default, because `ALTER TABLE` cannot add a random one. See
 * docs/TASK_ENGINE.md "Task presets".
 */
final class V157TaskPresetUids implements MigrationStep
{
    private const string INDEX_SQL = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_uid ON task_presets(uid)';

    public function targetVersion(): int
    {
        return 157;
    }

    public function describe(): string
    {
        return 'Giving every task preset a portable ID';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $ddl->addColumnIfMissing('task_presets', 'uid', 'TEXT');
        $ok = $ddl->columnExists('task_presets', 'uid')
            && $db->exec('UPDATE task_presets SET uid = lower(hex(randomblob(16))) WHERE uid IS NULL') !== false;
        $filled = $ok ? $db->changes() : 0;
        $ok = $ok && $db->exec(self::INDEX_SQL) !== false;
        if (!$ok) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not add task preset ids: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Added task_presets.uid and filled %s.', CountFormatter::withNoun($filled, 'preset id', 'preset ids')), LogCategory::forClass(self::class));

        return Result::success('Task presets have portable IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
