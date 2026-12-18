<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Core\Process\CommandRunner;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\Services\StatisticsWriterReader;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The {@see StatisticsWriterReader} a test of a MediaInfo read that does not read statistics tags
 * hands the service: its ffprobe is a path no machine has, so it never runs `$runner` or starts a
 * process, and leaves each record as it is.
 */
final class StatisticsWriterReaders
{
    public static function off(CommandRunner $runner): StatisticsWriterReader
    {
        return new StatisticsWriterReader(
            new SpyLogger(),
            $runner,
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(['ffprobe' => __DIR__ . '/no-such-directory/ffprobe']),
            new SystemMonotonicClock(),
            // Never asked, because a missing ffprobe starts no read.
            TempPathProviderFactory::under(sys_get_temp_dir()),
        );
    }
}
