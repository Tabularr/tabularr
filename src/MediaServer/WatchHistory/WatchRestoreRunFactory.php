<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;

/** Makes what the steps of one restore share. */
final readonly class WatchRestoreRunFactory
{
    /** @param null|callable(WatchRestoreLine): void $each */
    public function create(
        MediaServerWatchHistory $history,
        Connection $connection,
        string $baseUrl,
        WatchHistorySave $save,
        WatchRestoreRequest $request,
        WatchRestoreReport $report,
        WatchWriteLog $written,
        int $serverTime,
        bool $sameDatabase,
        ?callable $each,
    ): WatchRestoreRun {
        return new WatchRestoreRun($history, $connection, $baseUrl, $save, $request, $report, new PathMapper($connection->pathMappings), $written, new WatchClock($serverTime), $sameDatabase, $each);
    }
}
