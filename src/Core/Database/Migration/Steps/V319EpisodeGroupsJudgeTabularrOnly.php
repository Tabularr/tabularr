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
 * v318 to v319: Metadata Matches' Episode Matching area judges only the order Tabularr numbers a
 * series by, and no longer what a media server shows, which Media Server Matching judges, so a
 * series whose order in Tabularr has every file is Matched even while a server shows a file wrong.
 * See `EpisodeOrderGrouping`.
 *
 * The rule change changes what every stored group should be, so the step marks every series as
 * owed a new grouping and adds a row for a series that has none, and the background runner stores
 * the new groups in batches. Each series keeps its stored group until then, so a page shows the old
 * groups for the few minutes that takes on a large library rather than none. The step writes in one
 * statement, so a failure changes nothing, and a second run does the same again.
 */
final class V319EpisodeGroupsJudgeTabularrOnly implements MigrationStep
{
    public function targetVersion(): int
    {
        return 319;
    }

    public function describe(): string
    {
        return 'Grouping every series again by the episode order Tabularr numbers it by alone';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec("INSERT INTO cache_episode_order_groups (media_title_id, review_group, sort_title, owed)
                         SELECT id, NULL, COALESCE(title, ''), 1 FROM media_titles WHERE kind = 'series'
                         ON CONFLICT(media_title_id) DO UPDATE SET owed = 1")) {
            /** @var Result<null> */
            return Result::databaseFailure('Could not mark every series as owed a new episode order group: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<null> */
        return Result::success('Every series is owed a new episode order group.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
