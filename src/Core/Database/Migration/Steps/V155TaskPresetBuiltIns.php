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
 * v154 to v155: `task_presets.builtin_key` names the task declaration a built-in preset is
 * written from, unique where set. TaskPresetBuiltInSync writes those rows on boot.
 *
 * A preset menu now shows each preset's description. Until now the app filled it with the
 * task's own description when a preset was made, and no screen let a user write one, so
 * those copies are cleared. Edit Tracks presets keep theirs, because the recipe builder and
 * its seeded presets wrote real ones. See docs/TASK_ENGINE.md "Task presets".
 */
final class V155TaskPresetBuiltIns implements MigrationStep
{
    private const string INDEX_SQL = 'CREATE UNIQUE INDEX IF NOT EXISTS idx_task_presets_builtin_key ON task_presets(builtin_key)';

    /**
     * The Edit Tracks task key, fixed at this version. The settings bundle import clears the
     * same copies from a bundle written before it.
     */
    public const string EDIT_TRACKS_KEY = 'c89a360c';

    public function targetVersion(): int
    {
        return 155;
    }

    public function describe(): string
    {
        return 'Adding built-in task presets and clearing the task descriptions copied into presets';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $ddl->addColumnIfMissing('task_presets', 'builtin_key', 'TEXT');
        $clear = $db->prepare("UPDATE task_presets SET description = '' WHERE task_key <> :edit_tracks AND COALESCE(description, '') <> ''");
        $ok = $ddl->columnExists('task_presets', 'builtin_key')
            && $db->exec(self::INDEX_SQL) !== false
            && $clear !== false;
        if ($ok && $clear !== false) {
            $clear->bindValue(':edit_tracks', self::EDIT_TRACKS_KEY, SQLITE3_TEXT);
            $ok = $clear->execute() !== false;
        }
        if (!$ok) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not add built-in task presets: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $cleared = $db->changes();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Added task_presets.builtin_key; cleared %s.', CountFormatter::withNoun($cleared, 'copied preset description', 'copied preset descriptions')), LogCategory::forClass(self::class));

        return Result::success('Task presets take built-ins.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
