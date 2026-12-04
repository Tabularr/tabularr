<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Events\EventBuffer;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Logging\RequestLogContext;
use App\Core\Logging\TaskLogCapture;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\SystemMonotonicClock;

/**
 * A LoggerFactory whose task log scopes redirect a router no logger writes through, so a
 * test of a class that opens a scope writes no file.
 */
final class DetachedLoggerFactory
{
    public static function create(Config $config, RunOptions $runOptions): LoggerFactory
    {
        return new LoggerFactory(
            new SystemMonotonicClock(),
            $config,
            $runOptions,
            new TaskLogCapture(),
            new ProcessLogRouter(),
            new EventBuffer(),
            new LiveLogSink(new SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'),
            new AddressRedactor(),
            new RequestLogContext(),
        );
    }
}
