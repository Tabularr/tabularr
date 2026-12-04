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

/**
 * v134 to v135: deletes the stored row of the retired row status column setting.
 *
 * The status lane in the select column replaced the trailing status cell, and nothing reads
 * the key. See docs/LIVE_ROW_UPDATES.md "Status lane".
 */
final class V135RetiredRowStatusColumn implements MigrationStep
{
    public const string SETTING_KEY = 'ui.table_row_status_column';

    public function targetVersion(): int
    {
        return 135;
    }

    public function describe(): string
    {
        return 'Deleting the stored row of the retired row status column setting';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_key')) {
            return Result::success('app_settings absent.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $db->prepare('DELETE FROM app_settings WHERE setting_key = :key');
        if ($stmt === false) {
            return Result::databaseFailure('Could not prepare the delete of ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':key', self::SETTING_KEY, SQLITE3_TEXT);
        if ($stmt->execute() === false) {
            $error = $db->lastErrorMsg();
            $stmt->close();
            return Result::databaseFailure('Could not delete ' . self::SETTING_KEY . ': ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->close();

        return Result::success('Retired row status column setting deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
