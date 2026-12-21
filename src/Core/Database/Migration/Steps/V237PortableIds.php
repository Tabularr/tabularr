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
use App\Core\Utils\CountFormatter;

/**
 * v236 to v237: triggers and UI presets get a uid, which a settings import keeps.
 *
 * A trigger's hook URL names its uid in place of its row number, so every existing trigger
 * stores the path it answered at in `retired_hook_path`. Settings, Triggers shows it until
 * the new URL is copied, and Setup writes the new URL into the apps it set up itself.
 */
final class V237PortableIds implements MigrationStep
{
    public function targetVersion(): int
    {
        return 237;
    }

    public function describe(): string
    {
        return 'Giving every trigger and UI preset an ID that a settings import keeps';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $ddl->addColumnIfMissing('triggers', 'uid', 'TEXT');
        $ddl->addColumnIfMissing('triggers', 'retired_hook_path', 'TEXT');
        $ddl->addColumnIfMissing('ui_presets', 'uid', 'TEXT');
        $ok = $ddl->columnExists('triggers', 'uid') && $ddl->columnExists('triggers', 'retired_hook_path') && $ddl->columnExists('ui_presets', 'uid')
            && $db->exec("UPDATE triggers SET retired_hook_path = '/hooks/triggers/' || id WHERE uid IS NULL") !== false;
        $triggers = $ok ? $db->changes() : 0;
        $ok = $ok
            && $db->exec('UPDATE triggers SET uid = lower(hex(randomblob(16))) WHERE uid IS NULL') !== false
            && $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_triggers_uid ON triggers(uid)') !== false
            && $db->exec('UPDATE ui_presets SET uid = lower(hex(randomblob(16))) WHERE uid IS NULL') !== false;
        $presets = $ok ? $db->changes() : 0;
        foreach ($ok ? CurrentSchema::uiPresetUidStatements() : [] as $sql) {
            /* sql-identifier: uiPresetUidStatements() returns only literal DDL */
            $ok = $ok && $db->exec($sql) !== false;
        }
        if (!$ok) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not add the portable ids: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        $logger->info(sprintf('Gave %s and %s a uid.', CountFormatter::withNoun($triggers, 'trigger', 'triggers'), CountFormatter::withNoun($presets, 'UI preset', 'UI presets')), $category);

        return Result::success('Triggers and UI presets have portable IDs.', LogLevel::Debug)->withCategory($category);
    }
}
