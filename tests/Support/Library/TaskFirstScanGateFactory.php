<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskFirstScanGate;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\FirstScanHoldFactory;

/** Builds the first-scan launch gate over an in-memory list of pending libraries. */
final class TaskFirstScanGateFactory
{
    /** A gate for which every library has had its first scan. */
    public static function none(): TaskFirstScanGate
    {
        return self::over(InMemoryLibraryFirstScans::none());
    }

    public static function over(InMemoryLibraryFirstScans $firstScans): TaskFirstScanGate
    {
        return new TaskFirstScanGate($firstScans, FirstScanHoldFactory::over($firstScans), new ResultHandler(new SpyLogger()));
    }
}
