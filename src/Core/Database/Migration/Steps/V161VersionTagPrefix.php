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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * v160 to v161: an existing database keeps the version-tag prefix `MB` when the default
 * becomes `TB`, so a file already tagged `[MBv1]` bumps to `[MBv2]` rather than taking a
 * second tag.
 *
 * It stores `MB` wherever v160 read the default: no live row, or a live value that is not one
 * to eight letters. A valid stored prefix is left alone. A fresh database runs no step and
 * starts on `TB`.
 */
final class V161VersionTagPrefix implements MigrationStep
{
    public const string KEY = 'tasks.version_tag.prefix';

    /** The prefix an existing install keeps, which was the default up to v160. */
    public const string KEPT_PREFIX = 'MB';

    /** The prefixes v160 accepted. Any other stored value read as the default. */
    private const string VALID_PREFIX = '/^[A-Za-z]{1,8}$/';

    public function targetVersion(): int
    {
        return 161;
    }

    public function describe(): string
    {
        return 'Keeping the version-tag prefix of an existing install at MB';
    }

    /** True when v160 read this stored prefix as the default: no live row, or not one to eight letters. */
    public static function readsAsDefault(?string $stored): bool
    {
        return $stored === null || preg_match(self::VALID_PREFIX, trim($stored)) !== 1;
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $runner = new SqliteStatementRunner($db, $logger);
        $handler = new ResultHandler($logger);

        $row = $runner->fetchOne(
            'SELECT setting_value FROM app_settings WHERE setting_key = :key AND deleted_at IS NULL',
            [':key' => [self::KEY, SQLITE3_TEXT]],
            __METHOD__,
        )->log($handler, __METHOD__);
        if ($row->isFailure()) {
            return Result::databaseFailure('Could not read the version-tag prefix: ' . $row->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $stored = $row->getValue();
        if (!self::readsAsDefault($stored === null ? null : RowCast::string($stored['setting_value']))) {
            return Result::success('The version-tag prefix is the user\'s own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A deleted row holds the key, so it is revived rather than joined by a second. The
        // unique index on the key comes from the final ensure() sweep, which a database walked
        // up from the floor has not run yet, so this is no ON CONFLICT upsert.
        $bindings = [':key' => [self::KEY, SQLITE3_TEXT], ':value' => [self::KEPT_PREFIX, SQLITE3_TEXT]];
        $updated = $runner->execute(
            'UPDATE app_settings SET setting_value = :value, deleted_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE setting_key = :key',
            $bindings,
            __METHOD__,
        )->log($handler, __METHOD__);
        if ($updated->isFailure()) {
            return Result::databaseFailure('Could not store the version-tag prefix: ' . $updated->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ((int) $updated->getValue() === 0) {
            $inserted = $runner->execute(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)',
                $bindings,
                __METHOD__,
            )->log($handler, __METHOD__);
            if ($inserted->isFailure()) {
                return Result::databaseFailure('Could not store the version-tag prefix: ' . $inserted->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }

        $logger->info('Stored the version-tag prefix MB, which this install tagged files with by default.', LogCategory::forClass(self::class));

        return Result::success('The version-tag prefix stays MB.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
