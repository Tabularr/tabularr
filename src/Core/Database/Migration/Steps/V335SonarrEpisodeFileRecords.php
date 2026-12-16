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
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Each episode row of a media manager keeps in `mediamanager_entries.remote_file_id`
 * the record of the file Sonarr has on that episode, Sonarr's `episodeFileId`, so the episode map
 * gives a file Sonarr manages the episode Sonarr links it to rather than the one its file name
 * numbers, which differ where Sonarr imported a file under a release name onto another episode.
 *
 * Every existing row reads NULL until the next Get Latest from Media Managers reads the series'
 * episodes again, which it does for every series on every run, and until then a file is placed
 * by its file name as before. The step leaves that run owed, because a person who schedules none
 * would keep those files where they are. Nothing a person made changes.
 */
final class V335SonarrEpisodeFileRecords implements MigrationStep, LeavesRefreshOwed
{
    public function targetVersion(): int
    {
        return 335;
    }

    public function describe(): string
    {
        return 'Keeping which file Sonarr has on each episode';
    }

    /** @return list<OwedRefresh> */
    public function owedRefreshes(): array
    {
        return [
            new OwedRefresh(
                key       : 'sonarr_episode_files',
                preset    : 'force-populate-servarr',
                mediaKinds: [MediaKind::Series],
                title     : 'The episode Sonarr has each file on',
                benefit   : 'Puts each file on the episode Sonarr has it on, whatever its file name says, so the media table, the renames, and the NFO files agree with Sonarr.',
                cost      : OwedRefreshCost::Heavy,
            ),
        ];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing('mediamanager_entries', 'remote_file_id', 'INTEGER')) {
            return Result::databaseFailure('Could not add mediamanager_entries.remote_file_id: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Each episode of a media manager keeps the record of its file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
