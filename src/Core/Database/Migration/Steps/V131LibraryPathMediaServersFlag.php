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
 * v130 to v131: drops `library_paths.media_servers_disabled`.
 *
 * A path names its media servers in config.json `media_servers`, and an empty list is None,
 * so the flag has no state left to project. `library_path_media_servers` stays the projection
 * of the list. The table holds about 22 rows, so a plain `DROP COLUMN` costs nothing. See
 * docs/MEDIA_SERVERS.md "Which servers serve a path".
 */
final class V131LibraryPathMediaServersFlag implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 131;
    }

    public function describe(): string
    {
        return 'Removing the retired media server setting from library paths';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('library_paths', 'media_servers_disabled')) {
            return Result::success('The media server opt-out flag is already gone.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('ALTER TABLE library_paths DROP COLUMN media_servers_disabled') === false) {
            return Result::databaseFailure('Could not drop library_paths.media_servers_disabled: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Library paths no longer carry the media server opt-out flag.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
