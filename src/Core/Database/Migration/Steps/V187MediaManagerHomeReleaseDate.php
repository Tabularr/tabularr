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
 * v186 to v187: a media manager title keeps a home release date beside its release date.
 *
 * Radarr's premiere becomes the release date and its home release moves to this column. The
 * rows already stored fill it on the next Scan & Update.
 */
final class V187MediaManagerHomeReleaseDate implements MigrationStep
{
    public function targetVersion(): int
    {
        return 187;
    }

    public function describe(): string
    {
        return 'Keeping a movie\'s home release date apart from its release date';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediamanager_titles', 'home_release_date', 'TEXT');

        return Result::success('Home release date column added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
