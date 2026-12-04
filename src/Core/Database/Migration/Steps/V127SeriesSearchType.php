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
 * v126 to v127: the remembered top search filter names series where it named show.
 *
 * The global search's series type is spelled `series`, the title kind, so a stored filter
 * that kept `show` would drop series from every search. The value is a comma-separated list,
 * and only a whole `show` entry is rewritten. See docs/MEDIA_KINDS.md "The kind-spelling rule".
 */
final class V127SeriesSearchType implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string SETTING_KEY = 'ui.top_search_types';

    public const string OLD_TYPE = 'show';

    public const string NEW_TYPE = 'series';

    public function targetVersion(): int
    {
        return 127;
    }

    public function describe(): string
    {
        return 'Renaming the show type to series in the stored top search filter';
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

        $renamed = $this->renameStoredType($db);
        if ($renamed->isFailure()) {
            $db->exec('ROLLBACK');
            return $renamed;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored top search filter checked for the show type.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** The stored list with each `show` entry renamed, or null when it holds none. */
    public static function renamed(string $value): ?string
    {
        $types = array_map('trim', explode(',', $value));
        if (!in_array(self::OLD_TYPE, $types, true)) {
            return null;
        }

        return implode(',', array_map(
            static fn(string $type): string => $type === self::OLD_TYPE ? self::NEW_TYPE : $type,
            $types,
        ));
    }

    /** @return Result<null> */
    private function renameStoredType(SqliteConnection $db): Result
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
            $renamed = self::renamed(RowCast::string($row['setting_value'] ?? null));
            if ($renamed !== null) {
                $rewrites[RowCast::int($row['id'] ?? null)] = $renamed;
            }
        }
        if ($rewrites === []) {
            return Result::success('No stored top search filter names the show type.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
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

        return Result::success('Stored top search filter renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
