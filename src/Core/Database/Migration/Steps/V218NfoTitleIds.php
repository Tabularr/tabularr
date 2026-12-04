<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v217 to v218: a title's NFO values say which of their ids only an address named.
 *
 * Each file that named an id is read again by the next scan of its folder, because what is stored does
 * not say where the id stood. Its values stay until then. It deletes nothing.
 */
final class V218NfoTitleIds implements MigrationStep
{
    public function targetVersion(): int
    {
        return 218;
    }

    public function describe(): string
    {
        return 'Keeping which IDs of an NFO file only an address names';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_titles', 'address_ids_json', 'TEXT');
        foreach ([
            ...NfoSchema::ID_INDEXES,
            'UPDATE nfo_files SET read_owed = 1, content_hash = NULL
              WHERE deleted_at IS NULL AND id IN (
                SELECT nfo_file_id FROM nfo_titles WHERE COALESCE(tmdb_id, tvdb_id, imdb_id) IS NOT NULL)',
        ] as $sql) {
            /* sql-identifier: literals of this class and of NfoSchema */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not ready the IDs of NFO files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('IDs of NFO files readied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
