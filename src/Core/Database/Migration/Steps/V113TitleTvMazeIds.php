<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Config\Model\MediaKind;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * v112 to v113: a title stores its TVmaze id, as Sonarr, Jellyfin and Emby report it.
 *
 * The columns arrive empty. The next Scan & Update fills them, because a plain scan only
 * revisits titles it found changed. See docs/LIBRARY_SCAN_CONTRACT.md.
 */
final class V113TitleTvMazeIds implements MigrationStep, LeavesRefreshOwed
{
    /** Each table that gains the `tvmaze_id` column. */
    private const array TABLES = ['media_titles', 'mediamanager_titles', 'mediaserver_titles'];

    public function targetVersion(): int
    {
        return 113;
    }

    public function describe(): string
    {
        return 'Adding TVmaze IDs to titles';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'tvmaze_ids',
                preset    : 'scan-and-update',
                mediaKinds: [MediaKind::Series],
                title     : 'TVmaze IDs',
                benefit   : 'Matches series across Sonarr, Jellyfin, and Emby by TVmaze ID.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $table) {
            $ddl->addColumnIfMissing($table, 'tvmaze_id', 'INTEGER');
            if (!$ddl->columnExists($table, 'tvmaze_id')) {
                return Result::databaseFailure(sprintf('Could not add %s.tvmaze_id: %s', $table, $db->lastErrorMsg()));
            }
        }

        return Result::success('Title TVmaze IDs are present.');
    }
}
