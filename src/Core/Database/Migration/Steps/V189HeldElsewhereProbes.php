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
 * v188 to v189: a probe row can name the title that holds the media manager's item.
 *
 * Lidarr keeps one album per release group, so a second folder of one album is answered as
 * held at the folder Lidarr's album row went to. Every existing row stays a plain no match.
 */
final class V189HeldElsewhereProbes implements MigrationStep
{
    /** The index as this step made it, under the name its table had then. */
    private const string HELD_BY_INDEX
        = 'CREATE INDEX IF NOT EXISTS idx_mediamanager_title_probes_held_by ON mediamanager_title_probes(held_by_media_title_id) WHERE held_by_media_title_id IS NOT NULL';

    public function targetVersion(): int
    {
        return 189;
    }

    public function describe(): string
    {
        return 'Letting a probe row name the title that holds its media manager item';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediamanager_title_probes', 'held_by_media_title_id', 'INTEGER');
        if ($db->exec(self::HELD_BY_INDEX) === false) {
            return Result::databaseFailure('Failed creating idx_mediamanager_title_probes_held_by: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Probe rows can name a holding title.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
