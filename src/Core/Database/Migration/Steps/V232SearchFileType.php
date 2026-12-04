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
use App\Core\Utils\RowCast;

/**
 * v231 to v232: the remembered top search filter gains files where it held every type.
 *
 * A filter that holds all seven types of before means search everything, so it keeps meaning
 * that. A filter that holds only some types is a choice and stays as it is.
 */
final class V232SearchFileType implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string SETTING_KEY = 'ui.top_search_types';

    /** The types a filter could hold before files were one. */
    public const array OLD_TYPES = ['movie', 'series', 'episode', 'artist', 'album', 'track', 'person'];

    public const string NEW_TYPE = 'file';

    public function targetVersion(): int
    {
        return 232;
    }

    public function describe(): string
    {
        return 'Adding files to a stored top search filter that holds every type';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_value')) {
            return Result::success('app_settings absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $changed = $this->addFilesToStoredTypes($db);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');
            return $changed;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored top search filter checked for files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The stored list with files added, or null when it lacks an old type or has files already. */
    public static function withFiles(string $value): ?string
    {
        $types = array_map('trim', explode(',', $value));
        if (array_diff(self::OLD_TYPES, $types) !== [] || in_array(self::NEW_TYPE, $types, true)) {
            return null;
        }

        return $value . ',' . self::NEW_TYPE;
    }

    /** @return Result<null> */
    private function addFilesToStoredTypes(SqliteConnection $db): Result
    {
        $select = $db->prepare('SELECT id, setting_value FROM app_settings WHERE setting_key = :key');
        if ($select === false) {
            return Result::databaseFailure('Could not prepare the read of ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $select->bindValue(':key', self::SETTING_KEY, SQLITE3_TEXT);
        $rows = $select->execute();
        if ($rows === false) {
            $select->close();
            return Result::databaseFailure('Could not read ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $select->close();

        $rewrites = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (!is_array($row)) {
                continue;
            }
            $changed = self::withFiles(RowCast::string($row['setting_value'] ?? null));
            if ($changed !== null) {
                $rewrites[RowCast::int($row['id'] ?? null)] = $changed;
            }
        }
        if ($rewrites === []) {
            return Result::success('No stored top search filter holds every type.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $update = $db->prepare('UPDATE app_settings SET setting_value = :value WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the rewrite of ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($rewrites as $id => $value) {
            $update->reset();
            $update->bindValue(':value', $value, SQLITE3_TEXT);
            $update->bindValue(':id', $id, SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not rewrite ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $update->close();

        return Result::success('Files added to the stored top search filter.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
