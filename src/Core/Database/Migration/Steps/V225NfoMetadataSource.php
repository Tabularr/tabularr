<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * v224 to v225: the status of each NFO file, and the place of NFO files in the order of TVmaze's id.
 *
 * Every title an NFO file speaks for owes a merge, which the next scan repays. Stored field orders
 * that name none for TVmaze's id take the main order for it, where `MetadataSourcePrecedence` puts
 * NFO files after the media servers. No stored order names NFO files, so they take their place as
 * each is read.
 */
final class V225NfoMetadataSource implements MigrationStep
{
    private const string MAIN_ORDER = 'metadata.source_precedence';

    private const string FIELD_ORDERS = 'metadata.field_precedence';

    public function targetVersion(): int
    {
        return 225;
    }

    public function describe(): string
    {
        return 'Ranking NFO files as a metadata source';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_files', 'numbers_differ', NfoSchema::NUMBERS_DIFFER);
        $ddl->addGeneratedColumnIfMissing('nfo_files', 'status_json', NfoSchema::FILE_STATUS);
        $ddl->addGeneratedColumnIfMissing('nfo_files', 'file_name', NfoSchema::FILE_NAME);
        $ddl->addColumnIfMissing('owed_title_merges', 'data_went', CurrentSchema::OWED_MERGE_DATA_WENT);
        foreach ([
            'UPDATE nfo_files SET numbers_differ = 1 WHERE numbers_differ = 0 AND id IN (SELECT nfo_file_id FROM nfo_entries WHERE numbers_fit = 0)',
            "INSERT INTO owed_title_merges (media_title_id, owed_at, generation, data_went)
             SELECT DISTINCT media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0 FROM nfo_files WHERE media_title_id IS NOT NULL
             ON CONFLICT (media_title_id) DO NOTHING",
        ] as $sql) {
            if ($db->exec($sql) === false) {
                return self::failure('Could not bring the NFO files up to date: ' . $db->lastErrorMsg());
            }
        }

        return self::orderTvmazeIds($db);
    }

    /** @return Result<null> */
    private static function orderTvmazeIds(SqliteConnection $db): Result
    {
        $fields = self::stored($db, self::FIELD_ORDERS);
        if ($fields === null || isset($fields['tvmaze_id'])) {
            return Result::success('NFO files ranked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $fields['tvmaze_id'] = self::stored($db, self::MAIN_ORDER) ?? [];
        $statement = $db->prepare('UPDATE app_settings SET setting_value = :value WHERE setting_key = :key');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the field orders: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':value', Json::encodeValue($fields), SQLITE3_TEXT);
        $statement->bindValue(':key', self::FIELD_ORDERS, SQLITE3_TEXT);
        if ($statement->execute() === false) {
            return self::failure('Could not store the field orders: ' . $db->lastErrorMsg());
        }

        return Result::success('NFO files ranked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A stored setting's array, or null where none is stored or it cannot be read.
     *
     * @return array<mixed>|null
     */
    private static function stored(SqliteConnection $db, string $key): ?array
    {
        $value = $db->querySingle("SELECT setting_value FROM app_settings WHERE deleted_at IS NULL AND setting_key = '" . $key . "'");
        $decoded = is_string($value) ? Json::decodeValue($value, $problem) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
