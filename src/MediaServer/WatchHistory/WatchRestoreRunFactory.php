<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;

/** Makes what the steps of one restore share. */
final readonly class WatchRestoreRunFactory
{
    public function __construct(private ResultHandler $resultHandler) {}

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
        return new WatchRestoreRun($history, $connection, $baseUrl, $save, $request, $report, (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__), $written, new WatchClock($serverTime), $sameDatabase, $each);
    }
}
