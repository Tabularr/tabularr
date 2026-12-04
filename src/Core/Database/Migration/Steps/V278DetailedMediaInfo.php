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

/**
 * v277 to v278: an index of the files a fast MediaInfo read wrote, and the end of the setting
 * MediaInfo Parse Speed.
 *
 * Read Detailed MediaInfo asks every few minutes whether a file still holds a fast read, and
 * without the index that question reads every row of `mediainfo_general_tracks`. The index
 * holds only the rows whose `parse_speed` is `0`, so it is empty on a library read in detail.
 *
 * The setting `tasks.mediainfo_parse_speed` is replaced by `scan.detailed_mediainfo`, whose
 * default reads fast during a scan and in detail afterwards. Its row is deleted, so every
 * install starts on that default, and a row that chose the detailed read during the scan is
 * logged as a warning that says where to choose it again.
 */
final class V278DetailedMediaInfo implements MigrationStep
{
    public const string RETIRED_KEY = 'tasks.mediainfo_parse_speed';

    /** The stored value that read every file in detail during the scan. */
    private const string DETAILED_DURING_SCAN = '0.5';

    public function targetVersion(): int
    {
        return 278;
    }

    public function describe(): string
    {
        return 'Indexing the files that wait for their Detailed MediaInfo';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('mediainfo_general_tracks', 'parse_speed', CurrentSchema::MEDIAINFO_PARSE_SPEED);
        if ($db->exec(CurrentSchema::FAST_READ_INDEX) === false) {
            return Result::databaseFailure('Could not index the files a fast MediaInfo read wrote: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $value = $db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'tasks.mediainfo_parse_speed' AND deleted_at IS NULL");
        $stored = is_scalar($value) ? trim((string) $value) : null;

        $delete = $db->prepare('DELETE FROM app_settings WHERE setting_key = :key');
        if ($delete === false) {
            return Result::databaseFailure('Could not delete the MediaInfo Parse Speed setting: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $delete->bindValue(':key', self::RETIRED_KEY, SQLITE3_TEXT);
        if ($delete->execute() === false) {
            return Result::databaseFailure('Could not delete the MediaInfo Parse Speed setting: ' . $db->lastErrorMsg())->withCategory($category);
        }

        if ($stored === self::DETAILED_DURING_SCAN) {
            $logger->warning(
                'MediaInfo Parse Speed was Standard and is replaced by Detailed MediaInfo, which now reads each file fast during a scan and in detail afterwards. '
                . 'To read every file in detail during the scan again, set Detailed MediaInfo to During the Scan on the Scanning settings page.',
                $category,
            );
        }

        return Result::success('The files that wait for their Detailed MediaInfo are indexed.', LogLevel::Debug)->withCategory($category);
    }
}
