<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Models\TrashUnmonitorPlan;

/**
 * Unmonitors what a trash removes, so the media manager does not download it again, and
 * monitors it again after a restore.
 *
 * {@see MediaManagerTrashUnmonitors} holds one service per type, and
 * {@see TrashUnmonitorCoordinator} routes a title path or a restored file to it.
 */
interface MediaManagerTrashUnmonitor extends ConnectionPort
{
    /**
     * Decides what trashing these files of one title unmonitors, and changes nothing.
     *
     * @param array<int, array{mediaFileId: int|null, path: string}> $files Every file of the title in this trash, by the caller's key.
     */
    public function plan(string $titlePath, array $files): TrashUnmonitorPlan;

    /**
     * Switches off what the plan names and records it against each file, before any file
     * moves. A failure means nothing was unmonitored and the plan's files must stay put.
     *
     * @return Result<null>
     */
    public function apply(TrashUnmonitorPlan $plan): Result;

    /**
     * Monitors these items of one connection again, and returns what the restore's log says,
     * or null when the connection does not take file change updates.
     *
     * The ids were recorded when the file was trashed, which can be weeks ago, and a media
     * manager whose database was restored or rebuilt since gives them to other items. With a
     * `$restoredPath`, an id is monitored again only while the media manager holds its item in
     * a folder that holds that path. Null is for the run that unmonitored the items itself.
     *
     * @param list<int> $remoteIds
     */
    public function monitorAgain(Connection $connection, int $connectionId, MonitorTarget $target, array $remoteIds, ?string $restoredPath): ?string;
}
