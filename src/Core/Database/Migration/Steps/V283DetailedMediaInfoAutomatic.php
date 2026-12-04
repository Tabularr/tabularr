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
 * v282 to v283: an install whose Detailed MediaInfo is After a Fast Scan moves to Automatic.
 *
 * Automatic replaces After a Fast Scan as the default and as the recommended choice. It reads a
 * scan that finds many new files fast and in detail afterwards, as After a Fast Scan did, and it
 * reads a scan that finds up to 100 new files in detail right away. A row that holds `after`
 * now holds `auto`, and the other choices, Fast Scan Only and During the Scan, are kept.
 */
final class V283DetailedMediaInfoAutomatic implements MigrationStep
{
    public const string KEY = 'scan.detailed_mediainfo';

    /** The stored value of After a Fast Scan, which no choice spells any more. */
    public const string RETIRED_VALUE = 'after';

    /** The stored value of Automatic. */
    public const string AUTOMATIC = 'auto';

    public function targetVersion(): int
    {
        return 283;
    }

    public function describe(): string
    {
        return 'Making Automatic the choice of Detailed MediaInfo';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $update = $db->prepare(
            'UPDATE app_settings SET setting_value = :automatic, updated_at = CURRENT_TIMESTAMP WHERE setting_key = :key AND setting_value = :retired',
        );
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the move of Detailed MediaInfo to Automatic: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $update->bindValue(':automatic', self::AUTOMATIC, SQLITE3_TEXT);
        $update->bindValue(':key', self::KEY, SQLITE3_TEXT);
        $update->bindValue(':retired', self::RETIRED_VALUE, SQLITE3_TEXT);
        if ($update->execute() === false) {
            return Result::databaseFailure('Could not move Detailed MediaInfo to Automatic: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Detailed MediaInfo moved from After a Fast Scan to Automatic.', LogLevel::Debug)->withCategory($category);
    }
}
